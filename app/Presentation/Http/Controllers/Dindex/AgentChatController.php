<?php

namespace App\Presentation\Http\Controllers\Dindex;

use App\Business\Exceptions\ApiException;
use App\Business\Services\Dindex\AdminAgentToken;
use App\Business\Services\Dindex\DindexClient;
use App\Data\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The dashboard's AI agent page talks to these endpoints; they add the API key and the signed-in
 * admin, then pass D-INDEX's answer through (the stream unchanged, character by character).
 */
class AgentChatController extends Controller
{
    public function __construct(private readonly DindexClient $dindex) {}

    public function chat(Request $request): StreamedResponse|JsonResponse
    {
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:4000'],
            'conversationId' => ['nullable', 'string', 'max:64'],
            'confirmation' => ['nullable', 'array'],
            'confirmation.id' => ['required_with:confirmation', 'string', 'max:64'],
            'confirmation.accept' => ['required_with:confirmation', 'boolean'],
            'replyTo' => ['nullable', 'array'],
            'replyTo.at' => ['required_with:replyTo', 'string', 'max:64'],
            'attachments' => ['nullable', 'array', 'max:10'],
        ]);
        if (blank($data['message'] ?? null) && empty($data['confirmation']) && empty($data['attachments'])) {
            return response()->json(['code' => 'agents.invalid_message', 'detail' => 'Write a message first.'], 422);
        }
        $admin = $this->admin($request);

        try {
            $upstream = $this->dindex->streamMessage([
                'message' => $data['message'] ?? null,
                'confirmation' => $data['confirmation'] ?? null,
                'replyTo' => $data['replyTo'] ?? null,
                'attachments' => $data['attachments'] ?? null,
                'conversationId' => $data['conversationId'] ?? null,
            ] + $this->who($admin));
        } catch (Throwable $e) {
            return $this->failure($e);
        }

        $body = $upstream['body'];

        return response()->stream(function () use ($body): void {
            // Never close output buffers here: under Octane the PSR bridge owns
            // one and fails with a 500 when it is gone.
            while (! $body->eof()) {
                $chunk = $body->read(1024);
                if ($chunk === '') {
                    continue;
                }
                echo $chunk;
                if (ob_get_level() === 0) {
                    flush();
                }
                if (connection_aborted()) {
                    break;
                }
            }
        }, $upstream['status'], [
            'Content-Type' => $upstream['contentType'],
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function voice(Request $request): JsonResponse
    {
        $data = $request->validate(['conversationId' => ['nullable', 'string', 'max:64']]);
        $who = $this->who($this->admin($request));

        return $this->guard(fn () => $this->dindex->voiceSession(array_filter([
            'conversationId' => $data['conversationId'] ?? null,
            'voice' => (string) config('dindex.voice', 'Sulafat'),
        ]) + $who));
    }

    public function conversations(Request $request): JsonResponse
    {
        $customerId = AdminAgentToken::customerId($this->admin($request));

        return $this->guard(fn () => $this->dindex->conversations(
            $customerId,
            (int) $request->query('page', 1),
        ));
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        $customerId = AdminAgentToken::customerId($this->admin($request));

        return $this->guard(fn () => $this->dindex->messages(
            $conversation,
            $customerId,
            (int) $request->query('page', 1),
        ));
    }

    /** Unread Ask AI hint set by the D-INDEX webhook (badge + live chat refresh). */
    public function inbox(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $payload = Cache::get('dindex:agent:inbox:'.$admin->id);

        return response()->json(is_array($payload) ? $payload : ['unread' => 0]);
    }

    public function ackInbox(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        Cache::forget('dindex:agent:inbox:'.$admin->id);

        return response()->json(['ok' => true, 'unread' => 0]);
    }

    /** @return array{customerId: string, customerToken: string, customerName: string} */
    private function who(User $admin): array
    {
        return [
            'customerId' => AdminAgentToken::customerId($admin),
            'customerToken' => AdminAgentToken::issue($admin),
            'customerName' => (string) str((string) $admin->name)->trim()->before(' ')->limit(80, ''),
        ];
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);

        return $user;
    }

    private function guard(callable $call): JsonResponse
    {
        try {
            return response()->json($call());
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    private function failure(Throwable $e): JsonResponse
    {
        if ($e instanceof ApiException) {
            return response()->json(['code' => $e->errorCode, 'detail' => $e->getMessage()], $e->status);
        }
        report($e);

        return response()->json(['code' => 'dindex_unreachable', 'detail' => 'The AI agent is not reachable right now.'], 502);
    }
}
