<?php

namespace App\Presentation\Http\Controllers\Dindex;

use App\Business\Services\NotificationService;
use App\Data\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * D-INDEX → Rush notifications (scheduled tasks, agent messages).
 * Verify X-Dindex-Signature, ack fast, then surface the message to the admin.
 */
final class WebhookController
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function __invoke(Request $request): Response
    {
        $secret = (string) config('dindex.signing_secret');
        $body = $request->getContent();
        $header = (string) $request->header('X-Dindex-Signature', '');
        if ($secret === '') {
            Log::warning('dindex.webhook.rejected', ['reason' => 'empty_secret']);

            return response('unauthorized', 401);
        }
        if (! $this->signatureOk($secret, $body, $header)) {
            return response('unauthorized', 401);
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null)) {
            return response('bad request', 400);
        }

        $delivery = (string) ($request->header('X-Dindex-Delivery') ?: $event['id']);
        $cacheKey = 'dindex:webhook:'.$delivery;
        if (! Cache::add($cacheKey, 1, now()->addDays(2))) {
            return response('ok', 200);
        }

        $type = (string) ($event['type'] ?? $request->header('X-Dindex-Event') ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];

        if (in_array($type, ['task.completed', 'task.failed', 'agent.message', 'test'], true)) {
            $this->notifyAdmin($type, $data);
        }

        return response('ok', 200);
    }

    private function signatureOk(string $secret, string $body, string $header): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, null);
            if ($k !== null && $v !== null) {
                $parts[$k] = $v;
            }
        }
        $tRaw = (string) ($parts['t'] ?? '');
        $t = is_numeric($tRaw) ? (int) $tRaw : 0;
        if ($t > 1_000_000_000_000) {
            $t = (int) floor($t / 1000);
        }
        $v1 = (string) ($parts['v1'] ?? '');
        if ($header === '') {
            Log::warning('dindex.webhook.rejected', ['reason' => 'missing_signature_header', 'body_len' => strlen($body)]);

            return false;
        }
        if ($t < 1 || $v1 === '') {
            Log::warning('dindex.webhook.rejected', ['reason' => 'bad_header', 'header' => $header, 'body_len' => strlen($body)]);

            return false;
        }
        if (abs(time() - $t) > 300) {
            Log::warning('dindex.webhook.rejected', ['reason' => 'stale', 'skew' => time() - $t, 't' => $t, 'body_len' => strlen($body)]);

            return false;
        }

        $expected = hash_hmac('sha256', $t.'.'.$body, $secret);
        $expectedRawT = hash_hmac('sha256', $tRaw.'.'.$body, $secret);
        if ((strlen($expected) === strlen($v1) && hash_equals($expected, $v1))
            || (strlen($expectedRawT) === strlen($v1) && hash_equals($expectedRawT, $v1))) {
            return true;
        }

        $hint = json_decode($body, true);
        Log::warning('dindex.webhook.rejected', [
            'reason' => 'bad_signature',
            't' => $t,
            'body_len' => strlen($body),
            'v1_len' => strlen($v1),
            'event' => is_array($hint) ? ($hint['type'] ?? $hint['id'] ?? null) : null,
        ]);

        return false;
    }

    private function notifyAdmin(string $type, array $data): void
    {
        $customerId = (string) ($data['customerId'] ?? '');
        $message = (string) ($data['message'] ?? '');
        if ($message === '') {
            return;
        }

        $admin = $this->adminFromCustomerId($customerId);
        Log::info('dindex.webhook', [
            'type' => $type,
            'customerId' => $customerId,
            'taskId' => $data['taskId'] ?? null,
            'admin' => $admin?->id,
        ]);

        if (! $admin) {
            return;
        }

        [$titleEn, $titleAr] = match ($type) {
            'task.completed' => ['Scheduled task done', 'اكتملت المهمة المؤجلة'],
            'task.failed' => ['Scheduled task failed', 'فشلت المهمة المؤجلة'],
            'agent.message' => ['Ask AI', 'اسأل الذكاء الاصطناعي'],
            'test' => ['D-INDEX webhook test', 'اختبار ويب هوك D-INDEX'],
            default => ['Ask AI', 'اسأل الذكاء الاصطناعي'],
        };

        $conversationId = isset($data['conversationId']) ? (string) $data['conversationId'] : null;

        // Hint for the Ask AI drawer: badge while closed, soft-refresh while open.
        Cache::put('dindex:agent:inbox:'.$admin->id, [
            'unread' => 1,
            'conversationId' => $conversationId,
            'message' => $message,
            'type' => $type,
            'at' => now('UTC')->toIso8601String(),
        ], now()->addDays(7));

        try {
            $this->notifications->push($admin, [
                'title_en' => $titleEn,
                'title_ar' => $titleAr,
                'body_en' => $message,
                'body_ar' => $message,
                'route' => '/admin',
                'data' => [
                    'source' => 'dindex',
                    'category' => 'Ask AI',
                    'type' => $type,
                    'conversation_id' => $conversationId,
                    'task_id' => $data['taskId'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('dindex.webhook.notify_failed', ['error' => $e->getMessage()]);
        }
    }

    private function adminFromCustomerId(string $customerId): ?User
    {
        if ($customerId === '' || ! str_starts_with($customerId, 'rush-admin-')) {
            return null;
        }
        $publicId = substr($customerId, strlen('rush-admin-'));
        $admin = User::query()->where('public_id', $publicId)->first();

        return $admin && $admin->isAdmin() ? $admin : null;
    }
}
