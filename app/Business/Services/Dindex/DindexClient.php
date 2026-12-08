<?php

namespace App\Business\Services\Dindex;

use App\Business\Exceptions\ApiException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;

/** Talks to the D-INDEX public API from this server only (the key never reaches a browser). */
class DindexClient
{
    public function configured(): bool
    {
        return filled(config('dindex.api_key'));
    }

    /** @return array<string, mixed> */
    public function verify(array $body): array
    {
        return $this->json($this->http(180)->post('/api/public/v1/verify', $body));
    }

    /** @return array<string, mixed> */
    public function voiceSession(array $body): array
    {
        return $this->json($this->http(30)->post('/api/public/v1/agent/voice/sessions', $body));
    }

    /** @return array<string, mixed> */
    public function conversations(string $customerId, int $page = 1): array
    {
        return $this->json($this->http(30)->get('/api/public/v1/agent/conversations', [
            'customerId' => $customerId, 'page' => max(1, $page), 'pageSize' => 30,
        ]));
    }

    /** @return array<string, mixed> */
    public function messages(string $conversationId, string $customerId, int $page = 1): array
    {
        return $this->json($this->http(30)->get(
            '/api/public/v1/agent/conversations/'.rawurlencode($conversationId).'/messages',
            ['customerId' => $customerId, 'page' => max(1, $page), 'pageSize' => 50],
        ));
    }

    /**
     * Sends a message with Accept: text/event-stream and returns the open response,
     * so the caller can pass every event to the browser as it arrives.
     *
     * @return array{status: int, contentType: string, body: StreamInterface}
     */
    public function streamMessage(array $body): array
    {
        $response = $this->http(0)
            ->withHeaders(['Accept' => 'text/event-stream'])
            ->withOptions(['stream' => true, 'read_timeout' => 300])
            ->post('/api/public/v1/agent/messages', array_filter($body, fn ($v) => $v !== null));
        $psr = $response->toPsrResponse();

        return [
            'status' => $psr->getStatusCode(),
            'contentType' => $psr->getHeaderLine('Content-Type') ?: 'application/json',
            'body' => $psr->getBody(),
        ];
    }

    private function http(int $timeout): PendingRequest
    {
        if (! $this->configured()) {
            throw ApiException::make('dindex_not_configured', 'Set DINDEX_API_KEY on the server first.', 503);
        }

        return Http::baseUrl((string) config('dindex.base_url'))
            ->withToken((string) config('dindex.api_key'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(15)
            ->timeout($timeout);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $body = $response->json();
        if ($response->failed()) {
            $code = is_array($body) ? (string) ($body['code'] ?? 'dindex_error') : 'dindex_error';
            $detail = is_array($body) ? (string) ($body['detail'] ?? $body['title'] ?? 'D-INDEX error') : 'D-INDEX error';
            throw ApiException::make($code ?: 'dindex_error', $detail, $response->status() === 401 ? 502 : $response->status());
        }

        return is_array($body) ? $body : [];
    }
}
