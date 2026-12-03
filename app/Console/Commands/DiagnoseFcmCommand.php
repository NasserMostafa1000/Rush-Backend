<?php

namespace App\Console\Commands;

use App\Business\Services\FcmPushService;
use App\Business\Services\NotificationService;
use App\Data\Models\User;
use App\Data\Models\UserDeviceToken;
use App\Data\Models\UserRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Throwable;

class DiagnoseFcmCommand extends Command
{
    protected $signature = 'rush:fcm-diagnose
        {--send : Send a real test broadcast to all non-admin users with push enabled}
        {--audience=all : Broadcast audience when --send is used}';

    protected $description = 'Diagnose FCM config/OAuth and optionally send a test admin broadcast';

    public function handle(FcmPushService $fcm, NotificationService $notifications): int
    {
        $this->info('=== Rush FCM diagnose ===');
        $this->line('fake='.($fcm->isFake() ? 'true' : 'false'));
        $this->line('project_id='.(string) config('services.fcm.project_id'));
        $this->line('credentials='.(string) config('services.fcm.credentials'));
        $this->line('app_url='.(string) config('app.url'));
        $this->line('notification_image='.(string) config('services.fcm.notification_image'));

        $tokenCount = UserDeviceToken::query()->count();
        $usersWithTokens = UserDeviceToken::query()->distinct('user_id')->count('user_id');
        $pushEnabled = User::query()
            ->where('user_role_id', '!=', UserRole::ADMIN)
            ->where('push_notifications_enabled', true)
            ->count();
        $this->line("device_tokens={$tokenCount}");
        $this->line("users_with_tokens={$usersWithTokens}");
        $this->line("push_enabled_non_admin={$pushEnabled}");

        Cache::forget('rush:fcm:access_token');

        try {
            $ref = new ReflectionClass($fcm);
            $method = $ref->getMethod('accessToken');
            $method->setAccessible(true);
            $token = (string) $method->invoke($fcm);
            $this->info('oauth_ok len='.strlen($token));
        } catch (Throwable $e) {
            $this->error('oauth_fail: '.$e->getMessage());

            return self::FAILURE;
        }

        // Dry probe: call FCM with an obviously invalid token to confirm IAM/API access.
        try {
            $projectId = (string) config('services.fcm.project_id');
            $ref = new ReflectionClass($fcm);
            $method = $ref->getMethod('accessToken');
            $method->setAccessible(true);
            $accessToken = (string) $method->invoke($fcm);

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'token' => 'rush-diagnose-invalid-token',
                        'notification' => [
                            'title' => 'Rush diagnose',
                            'body' => 'IAM probe',
                        ],
                    ],
                ]);

            $status = $response->status();
            $errorStatus = data_get($response->json(), 'error.status');
            $errorMessage = data_get($response->json(), 'error.message');
            $this->line("iam_probe_http={$status}");
            $this->line('iam_probe_error_status='.(string) $errorStatus);
            $this->line('iam_probe_error_message='.(string) $errorMessage);

            if ($status === 403) {
                $this->error('IAM still denying cloudmessaging.messages.create');
            } elseif (in_array($status, [400, 404], true)) {
                $this->info('IAM looks OK (invalid token rejected as expected)');
            } else {
                $this->warn('Unexpected probe response — check logs');
            }
        } catch (Throwable $e) {
            $this->error('iam_probe_fail: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $this->option('send')) {
            $this->comment('Pass --send to broadcast a real test notification.');

            return self::SUCCESS;
        }

        if ($fcm->isFake()) {
            $this->error('FCM_FAKE=true — refusing to send. Set FCM_FAKE=false on the server.');

            return self::FAILURE;
        }

        $audience = (string) $this->option('audience');
        $stamp = now('UTC')->format('H:i:s');
        $this->warn("Sending broadcast audience={$audience} at {$stamp} UTC…");

        $job = new \App\Jobs\SendAdminBroadcastNotificationJob([
            'audience' => $audience,
            'title_en' => "Rush test {$stamp}",
            'title_ar' => "اختبار Rush {$stamp}",
            'body_en' => 'Server FCM diagnose broadcast. If you see this, push works.',
            'body_ar' => 'بث اختبار من السيرفر. إذا وصلتك الرسالة فالإشعارات تعمل.',
            'route' => null,
        ]);
        $job->handle($notifications);

        $this->info('Broadcast finished — check storage/logs/laravel.log for FCM send ok/failed lines.');

        return self::SUCCESS;
    }
}
