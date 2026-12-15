<?php

namespace App\Presentation\Http\Controllers\Api\Agent;

use App\Business\Exceptions\ApiException;
use App\Business\Services\Dindex\CustomerAgentToken;
use App\Business\Services\Dindex\DindexClient;
use App\Data\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The Rush app's AI assistant. Adds the API key and the signed-in customer,
 * then passes D-INDEX's server-sent events through unchanged.
 */
class CustomerAgentController extends Controller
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
        ]);
        if (blank($data['message'] ?? null) && empty($data['confirmation'])) {
            return response()->json(['code' => 'agents.invalid_message', 'detail' => 'Write a message first.'], 422);
        }
        $user = $this->user($request);

        try {
            $upstream = $this->dindex->streamMessage([
                'message' => $data['message'] ?? null,
                'confirmation' => $data['confirmation'] ?? null,
                'conversationId' => $data['conversationId'] ?? null,
            ] + $this->who($user));
        } catch (Throwable $e) {
            return $this->failure($e);
        }

        $body = $upstream['body'];

        return response()->stream(function () use ($body): void {
            // Never close output buffers: under Octane the PSR bridge owns one.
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

    public function conversations(Request $request): JsonResponse
    {
        $id = CustomerAgentToken::customerId($this->user($request));

        return $this->guard(fn () => $this->dindex->conversations($id, (int) $request->query('page', 1)));
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        $id = CustomerAgentToken::customerId($this->user($request));

        return $this->guard(fn () => $this->dindex->messages($conversation, $id, (int) $request->query('page', 1)));
    }

    /** @return array{customerId: string, customerToken: string, customerName: string} */
    private function who(User $user): array
    {
        return [
            'customerId' => CustomerAgentToken::customerId($user),
            'customerToken' => CustomerAgentToken::issue($user),
            'customerName' => (string) str((string) $user->name)->trim()->before(' ')->limit(80, ''),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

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

        return response()->json(['code' => 'dindex_unreachable', 'detail' => 'The assistant is not reachable right now.'], 502);
    }
}
