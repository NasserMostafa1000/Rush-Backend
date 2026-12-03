<?php

namespace App\Jobs;

use App\Business\Services\NotificationService;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendAdminBroadcastNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array{
     *   title_en: string,
     *   title_ar: string,
     *   body_en: string,
     *   body_ar: string,
     *   route?: string|null,
     *   audience: string,
     * }  $payload
     */
    public function __construct(public readonly array $payload)
    {
    }

    public function handle(NotificationService $notifications): void
    {
        $audience = (string) ($this->payload['audience'] ?? 'all');
        $query = User::query()
            ->where('user_role_id', '!=', UserRole::ADMIN)
            ->where('push_notifications_enabled', true);

        $roleId = match ($audience) {
            'customers' => UserRole::PERSONAL,
            'stores' => UserRole::STORE,
            'drivers' => UserRole::DRIVER,
            default => null,
        };
        if ($roleId !== null) {
            $query->where('user_role_id', $roleId);
        } elseif ($audience === 'customers_and_stores') {
            $query->whereIn('user_role_id', [UserRole::PERSONAL, UserRole::STORE]);
        }

        $created = 0;
        $pushed = 0;
        $fcmFake = 0;
        $fcmZero = 0;
        $errors = 0;

        Log::info('Admin broadcast started', [
            'audience' => $audience,
            'title_en' => $this->payload['title_en'] ?? null,
            'title_ar' => $this->payload['title_ar'] ?? null,
        ]);

        $query->orderBy('id')->chunkById(100, function ($users) use ($notifications, &$created, &$pushed, &$fcmFake, &$fcmZero, &$errors): void {
            foreach ($users as $user) {
                try {
                    $result = $notifications->pushWithDelivery($user, [
                        'title_en' => $this->payload['title_en'],
                        'title_ar' => $this->payload['title_ar'],
                        'body_en' => $this->payload['body_en'],
                        'body_ar' => $this->payload['body_ar'],
                        'route' => $this->payload['route'] ?? null,
                        'data' => [
                            'type' => 'admin_broadcast',
                            'category' => 'Service update',
                            'app_name' => 'Rush',
                        ],
                    ]);
                    $created++;
                    $sent = (int) ($result['fcm_sent'] ?? 0);
                    $fake = (bool) ($result['fcm_fake'] ?? false);
                    if ($fake) {
                        $fcmFake++;
                    }
                    if ($sent > 0) {
                        $pushed++;
                    } else {
                        $fcmZero++;
                    }
                } catch (Throwable $e) {
                    $errors++;
                    Log::warning('Admin broadcast failed for user', [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        Log::info('Admin broadcast completed', [
            'audience' => $audience,
            'created' => $created,
            'pushed' => $pushed,
            'fcm_fake_users' => $fcmFake,
            'fcm_zero_users' => $fcmZero,
            'errors' => $errors,
        ]);
    }
}
