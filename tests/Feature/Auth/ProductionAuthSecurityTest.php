<?php

namespace Tests\Feature\Auth;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Auth must not let anyone into someone else's account with production settings. */
class ProductionAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+971501234567';

    private \OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'rush.auth.allow_unsigned_social_tokens' => false,
            'rush.auth.phone_otp_required' => true,
            'rush.auth.phone_otp_demo' => null,
            'rush.auth.firebase_project_id' => 'rush-test',
            'rush.auth.google_client_ids' => 'rush-client',
        ]);

        $conf = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n");
        $options = ['config' => $conf, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $this->key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'test'], $this->key, $options);
        openssl_x509_export(openssl_csr_sign($csr, null, $this->key, 1, $options), $certificate);
        unlink($conf);

        Http::fake([
            'www.googleapis.com/*' => Http::response(['kid1' => $certificate]),
            'oauth2.googleapis.com/*' => Http::response([
                'sub' => 'google-1',
                'aud' => 'rush-client',
                'email' => 'me@example.com',
                'email_verified' => 'true',
            ]),
        ]);
    }

    private function token(array $claims = [], array $header = []): string
    {
        $encode = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $data = $encode(json_encode($header + ['alg' => 'RS256', 'kid' => 'kid1'])).'.'.$encode(json_encode($claims + [
            'iss' => 'https://securetoken.google.com/rush-test',
            'aud' => 'rush-test',
            'sub' => 'uid-1',
            'iat' => time() - 5,
            'auth_time' => time() - 5,
            'exp' => time() + 3600,
            'phone_number' => self::PHONE,
        ]));
        openssl_sign($data, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $data.'.'.$encode($signature);
    }

    private function phoneLogin(?string $token)
    {
        return $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'phone',
            'phone' => self::PHONE,
            'token' => $token,
        ]);
    }

    public function test_real_firebase_token_can_register_and_login(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => self::PHONE,
            'token' => $this->token(),
            'user_type' => 'personal',
        ])->assertCreated();

        $this->phoneLogin($this->token())->assertOk();
    }

    public function test_missing_static_or_forged_codes_are_rejected(): void
    {
        User::factory()->create(['phone' => '971501234567']);

        $this->phoneLogin(null)->assertStatus(422);
        foreach (['123456', '1234', '6767'] as $code) {
            $this->phoneLogin($code)->assertUnauthorized();
        }
        $this->phoneLogin($this->token(['phone_number' => '+971509999999']))->assertUnauthorized();
        $this->phoneLogin($this->token(['aud' => 'other-app']))->assertUnauthorized();
        $this->phoneLogin($this->token(['exp' => time() - 600]))->assertUnauthorized();
        $this->phoneLogin($this->token([], ['alg' => 'none']))->assertUnauthorized();
        $this->phoneLogin(substr($this->token(), 0, -20).str_repeat('A', 20))->assertUnauthorized();
    }

    public function test_registering_someone_elses_phone_without_code_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => self::PHONE,
            'user_type' => 'driver',
        ])->assertStatus(422);
    }

    public function test_test_tokens_cannot_open_accounts_by_email(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response([], 400)]);
        config(['rush.auth.google_client_ids' => '']);
        User::factory()->create(['email' => 'admin@rush.app', 'user_role_id' => UserRole::ADMIN]);

        foreach (['google', 'apple'] as $provider) {
            foreach (['login', 'register'] as $action) {
                $this->postJson("/api/v1/auth/$action", [
                    'login_provider_name' => $provider,
                    'token' => 'test:attacker:admin@rush.app:X',
                    'user_type' => 'personal',
                ])->assertUnauthorized();
            }
        }
    }

    public function test_google_login_cannot_claim_an_account_by_typing_its_phone(): void
    {
        $victim = User::factory()->create(['phone' => '971501234567', 'email' => 'victim@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'google',
            'token' => 'real-google-token',
            'phone' => self::PHONE,
            'user_type' => 'personal',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'otp_required');

        $this->assertNull($victim->fresh()->google_id);
    }

    public function test_google_login_opens_the_phone_account_only_after_otp(): void
    {
        $victim = User::factory()->create(['phone' => '971501234567', 'email' => 'victim@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'google',
            'token' => 'real-google-token',
            'otp_token' => $this->token(),
            'phone' => self::PHONE,
            'user_type' => 'personal',
        ])->assertOk();

        $this->assertSame('google-1', $victim->fresh()->google_id);
    }

    public function test_google_tokens_from_other_apps_are_rejected(): void
    {
        config(['rush.auth.google_client_ids' => 'some-other-client']);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'google',
            'token' => 'real-google-token',
            'phone' => self::PHONE,
        ])->assertUnauthorized();
    }

    public function test_social_login_never_opens_an_admin_account(): void
    {
        User::factory()->create(['email' => 'me@example.com', 'user_role_id' => UserRole::ADMIN]);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'google',
            'token' => 'real-google-token',
        ])->assertForbidden();
    }
}
