<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Services\Concerns\BroadcastsNotifications;
use App\Business\Services\Concerns\NotifiesTripProgress;
use App\Data\Models\AppNotification;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Support\Str;

class NotificationService
{
    use BroadcastsNotifications;
    use NotifiesTripProgress;

    public function __construct(
        private readonly H3Service $h3,
        private readonly FcmPushService $fcm,
        private readonly SmartCache $cache,
    ) {}

    /**
     * @param  array{
     *   title_en: string,
     *   title_ar: string,
     *   body_en: string,
     *   body_ar: string,
     *   route?: string|null,
     *   data?: array|null
     * }  $payload
     */
    public function push(User $user, array $payload): AppNotification
    {
        return $this->pushWithDelivery($user, $payload)['notification'];
    }

    /**
     * @param  array{
     *   title_en: string,
     *   title_ar: string,
     *   body_en: string,
     *   body_ar: string,
     *   route?: string|null,
     *   data?: array|null
     * }  $payload
     * @return array{notification: AppNotification, fcm_sent: int, fcm_fake: bool}
     */
    public function pushWithDelivery(User $user, array $payload): array
    {
        $notification = AppNotification::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->id,
            'title_en' => $payload['title_en'],
            'title_ar' => $payload['title_ar'],
            'body_en' => $payload['body_en'],
            'body_ar' => $payload['body_ar'],
            'route' => $payload['route'] ?? null,
            'data' => $payload['data'] ?? null,
        ]);

        $this->cache->invalidateNotifications((int) $user->id);

        $lang = $user->preferred_language === 'ar' ? 'ar' : 'en';
        $title = $lang === 'ar' ? $payload['title_ar'] : $payload['title_en'];
        $body = $lang === 'ar' ? $payload['body_ar'] : $payload['body_en'];
        $channel = $user->user_role_id === UserRole::DRIVER
            ? 'rush_driver_alerts'
            : 'rush_customer_alerts';

        $appName = (string) config('services.fcm.app_name', 'Rush');

        $fcm = $this->fcm->sendToUser($user, [
            'title' => $title,
            'body' => $body,
            'channel_id' => $channel,
            'app_name' => $appName,
            'tag' => $this->trayTag($payload['data'] ?? [], $notification->public_id),
            'data' => array_merge($payload['data'] ?? [], [
                'route' => $payload['route'] ?? null,
                'notification_id' => $notification->public_id,
                'app_name' => $appName,
                'locale' => $lang,
            ]),
        ]);

        return [
            'notification' => $notification,
            'fcm_sent' => (int) ($fcm['sent'] ?? 0),
            'fcm_fake' => (bool) ($fcm['fake'] ?? false),
        ];
    }

    /** Same tag replaces the older tray entry: one per order, never one for the whole app. */
    private function trayTag(array $data, string $fallback): string
    {
        $orderId = $data['order_id'] ?? null;
        if (! $orderId) {
            return 'rush-'.$fallback;
        }

        return (($data['type'] ?? '') === 'new_order_offer' ? 'offer-' : 'order-').$orderId;
    }

    public function listFor(User $user, int $limit = 50): array
    {
        // The app's current language (Accept-Language), so the inbox switches
        // the moment the user changes it; one cache entry per language.
        $lang = $this->displayLanguage($user);

        return $this->cache->remember(
            $this->cache->notificationsKey((int) $user->id, $lang),
            function () use ($user, $limit, $lang) {
                $items = AppNotification::query()
                    ->where('user_id', $user->id)
                    ->orderByDesc('id')
                    ->limit($limit)
                    ->get();

                return [
                    'notifications' => $items->map(fn (AppNotification $n) => $this->present($n, $user, $lang))->values()->all(),
                    'unread_count' => AppNotification::query()
                        ->where('user_id', $user->id)
                        ->whereNull('read_at')
                        ->count(),
                ];
            },
            $this->cache->manager()->ttlFor('metrics'),
        );
    }

    public function markRead(User $user, string $publicId): array
    {
        $notification = AppNotification::query()
            ->where('user_id', $user->id)
            ->where('public_id', $publicId)
            ->firstOrFail();

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now('UTC')])->save();
            $this->cache->invalidateNotifications((int) $user->id);
        }

        return ['notification' => $this->present($notification->fresh(), $user)];
    }

    public function markAllRead(User $user): array
    {
        $updated = AppNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now('UTC')]);

        if ($updated > 0) {
            $this->cache->invalidateNotifications((int) $user->id);
        }

        return ['updated' => $updated];
    }

    private function displayLanguage(User $user): string
    {
        $app = app()->getLocale();
        if (request()->hasHeader('Accept-Language') && in_array($app, ['en', 'ar'], true)) {
            return $app;
        }

        return $user->preferred_language === 'ar' ? 'ar' : 'en';
    }

    private function present(AppNotification $n, User $user, ?string $lang = null): array
    {
        $lang ??= $this->displayLanguage($user);
        $data = is_array($n->data) ? $n->data : [];
        $category = (string) ($data['category'] ?? $this->inferCategory($n->route, $data));

        return [
            'id' => $n->public_id,
            // Preferred-language only — never return both locales to the client.
            'title' => $lang === 'ar' ? $n->title_ar : $n->title_en,
            'body' => $lang === 'ar' ? $n->body_ar : $n->body_en,
            'locale' => $lang,
            'route' => $n->route,
            'data' => $data,
            'category' => $category,
            'is_read' => $n->isRead(),
            'read_at' => $n->read_at?->utc()->toIso8601String(),
            'created_at' => $n->created_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function inferCategory(?string $route, array $data): string
    {
        $type = strtolower((string) ($data['type'] ?? ''));
        $source = strtolower((string) ($data['source'] ?? ''));
        if ($source === 'dindex' || str_starts_with($type, 'task.') || $type === 'agent.message') {
            return 'Ask AI';
        }
        if (str_contains($type, 'payout') || str_contains($type, 'earning') || str_contains($type, 'wallet')) {
            return 'Earnings';
        }
        if (str_contains($type, 'verif') || str_contains($type, 'document')) {
            return 'Documents';
        }
        if (str_contains((string) $route, 'order') || str_contains($type, 'rating') || str_contains($type, 'delivery')) {
            return 'Orders';
        }

        return 'Service update';
    }
}
