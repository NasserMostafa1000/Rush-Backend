<?php

namespace Tests\Feature\Auth;

use App\Business\Services\AccountService;
use App\Data\Models\AccountRecoveryRequest;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverWallet;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountDeletionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function register(string $phone, string $type = 'personal'): array
    {
        return $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => $phone,
            'user_type' => $type,
            'name' => 'Test',
        ])->assertCreated()->json();
    }

    public function test_deleted_number_can_sign_up_again(): void
    {
        $reg = $this->register('971501110001');
        $token = $reg['token'];
        $old = User::query()->where('phone', '971501110001')->firstOrFail();
        \App\Data\Models\SavedAddress::query()->create([
            'user_id' => $old->id, 'label' => 'home', 'address' => 'Villa 1', 'latitude' => 25.1, 'longitude' => 55.2,
        ]);

        $this->withToken($token)->getJson('/api/v1/auth/account/deletion-summary')
            ->assertOk()->assertJsonPath('summary.can_delete', true);
        $this->withToken($token)->postJson('/api/v1/auth/account/delete', ['confirm' => true, 'reason' => 'test'])
            ->assertOk();

        $gone = User::withTrashed()->findOrFail($old->id);
        $this->assertNotNull($gone->deleted_at);
        $this->assertNull($gone->phone);
        $this->assertNull($gone->email);
        $this->assertSame(0, $gone->tokens()->count());

        // Old token is dead; the number is unknown now.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['login_provider_name' => 'phone', 'phone' => '971501110001'])
            ->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        // The same number opens a new, empty account.
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone', 'phone' => '971501110001', 'name' => 'Again', 'user_type' => 'personal',
        ])->assertCreated()->assertJsonPath('user.name', 'Again');
        $new = User::query()->where('phone', '971501110001')->firstOrFail();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(0, (int) $new->loyalty_points);
        $this->assertSame(0, \App\Data\Models\SavedAddress::query()->where('user_id', $new->id)->count());
    }

    public function test_deleted_driver_can_register_again(): void
    {
        Storage::fake('r2');
        $reg = $this->register('971501110077', 'driver');
        $token = $reg['token'];
        $this->withToken($token)->post('/api/v1/driver/documents', [
            'national_id_front' => UploadedFile::fake()->create('a.jpg', 40, 'image/jpeg'),
            'personal_photo' => UploadedFile::fake()->create('c.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->withToken($token)->post('/api/v1/driver/vehicle', [
            'transportation' => 'motorcycle', 'model' => 'Boxer', 'plate_number' => 'D-77',
            'vehicle_image' => UploadedFile::fake()->create('v.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $old = User::query()->where('phone', '971501110077')->firstOrFail();

        $this->withToken($token)->postJson('/api/v1/auth/account/delete', ['confirm' => true])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone', 'phone' => '971501110077', 'name' => 'New Captain', 'user_type' => 'driver',
        ])->assertCreated()
            ->assertJsonPath('user.driver.verification_status', 'incomplete');
    }

    public function test_account_with_password_needs_it_to_delete(): void
    {
        $reg = $this->register('971501110008');
        User::query()->where('phone', '971501110008')->first()->forceFill(['password' => 'secret-pass-1'])->save();
        $this->withToken($reg['token'])->getJson('/api/v1/auth/account/deletion-summary')->assertJsonPath('summary.needs_password', true);
        $this->withToken($reg['token'])->postJson('/api/v1/auth/account/delete', ['confirm' => true, 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('code', 'password_invalid');
        $this->withToken($reg['token'])->postJson('/api/v1/auth/account/delete', ['confirm' => true, 'password' => 'secret-pass-1'])->assertOk();
        $this->assertNull(User::query()->where('phone', '971501110008')->first());
    }

    public function test_delete_requires_explicit_confirmation(): void
    {
        $reg = $this->register('971501110002');
        $this->withToken($reg['token'])->postJson('/api/v1/auth/account/delete', [])->assertStatus(422);
        $this->assertNull(User::query()->where('phone', '971501110002')->first()->deleted_at);
    }

    public function test_driver_with_wallet_debt_cannot_delete(): void
    {
        $reg = $this->register('971501110003', 'driver');
        $user = User::query()->where('phone', '971501110003')->first();
        DriverWallet::query()->create(['user_id' => $user->id, 'balance' => -12, 'pending_payout' => 0]);

        $this->withToken($reg['token'])->postJson('/api/v1/auth/account/delete', ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'account_delete_blocked');
        $this->assertNull($user->fresh()->deleted_at);
    }

    public function test_identity_recovery_then_admin_approval_moves_the_account(): void
    {
        Storage::fake(config('filesystems.default'));
        Mail::fake();
        $this->register('971501110004', 'driver');
        $driver = User::query()->where('phone', '971501110004')->first();

        $this->postJson('/api/v1/auth/recovery/options', ['old_phone' => '0501110004'])
            ->assertOk()->assertJsonPath('options.identity', true);

        $this->post('/api/v1/auth/recovery', [
            'old_phone' => '0501110004',
            'new_phone' => '0501119999',
            'method' => 'identity',
            'emirates_id' => '784199012345671',
            'contact_email' => 'driver@example.com',
            'id_front' => UploadedFile::fake()->image('id.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $req = AccountRecoveryRequest::query()->firstOrFail();
        $this->assertSame('pending', $req->status);
        $this->assertSame('971501119999', $req->new_phone);

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        app(AccountService::class)->approveRecovery($req, $admin, 'ok');

        $this->assertSame('971501119999', $driver->fresh()->phone);
        $this->assertSame('approved', $req->fresh()->status);
        $this->postJson('/api/v1/auth/login', ['login_provider_name' => 'phone', 'phone' => '971501119999'])->assertOk();
    }

    public function test_recovery_rejects_a_number_already_in_use(): void
    {
        $this->register('971501110005', 'driver');
        $this->register('971501110006');
        DriverProfile::query()->where('user_id', User::query()->where('phone', '971501110005')->value('id'))
            ->update(['emergency_contact_phone' => '971501117777']);

        $this->post('/api/v1/auth/recovery', [
            'old_phone' => '971501110005',
            'new_phone' => '971501110006',
            'method' => 'emergency_phone',
            'emergency_token' => '123456',
        ], ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'recovery_phone_taken');
    }

    public function test_dashboard_lists_and_rejects_a_recovery_request(): void
    {
        Mail::fake();
        $this->register('971501110007', 'driver');
        $driver = User::query()->where('phone', '971501110007')->first();
        $req = AccountRecoveryRequest::query()->create([
            'user_id' => $driver->id, 'method' => 'identity', 'old_phone' => '971501110007',
            'new_phone' => '971501118888', 'contact_email' => 'd@example.com', 'status' => 'pending',
        ]);
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web')->withSession(['admin_locale' => 'ar'])
            ->get('/admin/account-recoveries')->assertOk()->assertSee('971501118888');
        \Livewire\Livewire::test(\App\Filament\Resources\AccountRecoveryResource\Pages\ManageAccountRecoveries::class)
            ->callTableAction('view', $req)->assertHasNoTableActionErrors()
            ->callTableAction('reject', $req, data: ['note' => 'ID not clear'])->assertHasNoTableActionErrors();
        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertSame('971501110007', $driver->fresh()->phone);
    }
    public function test_customer_recovers_instantly_with_password_and_wrong_password_is_rejected(): void
    {
        Mail::fake();
        $this->register('971501110020');
        $user = User::query()->where('phone', '971501110020')->first();
        $user->forceFill(['password' => bcrypt('secret-pass-1')])->save();

        $this->postJson('/api/v1/auth/recovery/options', ['old_phone' => '0501110020'])
            ->assertOk()
            ->assertJsonPath('options.password', true)
            ->assertJsonPath('options.identity', false);

        $this->postJson('/api/v1/auth/recovery', [
            'old_phone' => '0501110020', 'new_phone' => '0501110021',
            'method' => 'password', 'password' => 'wrong',
        ])->assertStatus(422);
        $this->assertSame('971501110020', $user->fresh()->phone);

        $this->postJson('/api/v1/auth/recovery', [
            'old_phone' => '0501110020', 'new_phone' => '0501110021',
            'method' => 'password', 'password' => 'secret-pass-1',
        ])->assertCreated()->assertJsonPath('request.status', 'approved');

        $this->assertSame('971501110021', $user->fresh()->phone);
    }

    public function test_customer_cannot_use_identity_recovery(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->register('971501110030');

        $this->post('/api/v1/auth/recovery', [
            'old_phone' => '0501110030', 'new_phone' => '0501110031', 'method' => 'identity',
            'emirates_id' => '784199012345671',
            'id_front' => UploadedFile::fake()->image('id.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_driver_email_code_moves_the_number_at_once(): void
    {
        Mail::fake();
        $this->register('971501110040', 'driver');
        $driver = User::query()->where('phone', '971501110040')->first();
        $driver->forceFill(['email' => 'drv40@example.com'])->save();

        $code = null;
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($body) use (&$code) {
            preg_match('/\b(\d{6})\b/', $body, $m);
            $code = $m[1];
        });
        $this->postJson('/api/v1/auth/recovery/email-code', ['old_phone' => '0501110040'])->assertOk();
        Mail::shouldReceive('raw')->andReturnNull();

        $this->postJson('/api/v1/auth/recovery', [
            'old_phone' => '0501110040', 'new_phone' => '0501110041',
            'method' => 'email', 'email_code' => $code,
        ])->assertCreated()->assertJsonPath('request.status', 'approved');

        $this->assertSame('971501110041', $driver->fresh()->phone);
    }
    public function test_driver_polls_identity_request_status_with_its_secret(): void
    {
        Storage::fake(config('filesystems.default'));
        Mail::fake();
        $this->register('971501110050', 'driver');

        $this->post('/api/v1/auth/recovery', [
            'old_phone' => '0501110050', 'new_phone' => '0501110051', 'method' => 'identity',
            'emirates_id' => '784199012345671',
            'id_front' => UploadedFile::fake()->image('id.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'recovery_email_required');

        $res = $this->post('/api/v1/auth/recovery', [
            'old_phone' => '0501110050', 'new_phone' => '0501110051', 'method' => 'identity',
            'emirates_id' => '784199012345671', 'contact_email' => 'd50@example.com',
            'id_front' => UploadedFile::fake()->image('id.jpg'),
            'selfie' => UploadedFile::fake()->image('selfie.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $id = $res->json('request.id');
        $secret = $res->json('request.status_token');
        $this->assertNotEmpty($secret);

        $this->postJson('/api/v1/auth/recovery/status', ['id' => $id, 'status_token' => 'wrong'])->assertNotFound();
        $this->postJson('/api/v1/auth/recovery/status', ['id' => $id, 'status_token' => $secret])
            ->assertOk()->assertJsonPath('request.status', 'pending');

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        app(AccountService::class)->rejectRecovery(AccountRecoveryRequest::query()->findOrFail($id), $admin, 'ID photo is blurry');

        $this->postJson('/api/v1/auth/recovery/status', ['id' => $id, 'status_token' => $secret])
            ->assertOk()
            ->assertJsonPath('request.status', 'rejected')
            ->assertJsonPath('request.admin_note', 'ID photo is blurry');
    }
}
