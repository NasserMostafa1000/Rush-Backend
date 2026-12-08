<?php

namespace App\Presentation\Http\Controllers\Dindex;

use App\Business\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/** POST /api/dindex/mcp — called only by D-INDEX, with our access token. */
class McpController extends Controller
{
    public function __invoke(Request $request, McpServer $server): JsonResponse|Response
    {
        if (! $this->authorized($request)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }
        if (! $request->isMethod('post')) {
            return response('', 405, ['Allow' => 'POST']);
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }

        $isBatch = array_is_list($payload);
        $replies = array_values(array_filter(array_map(
            fn ($message) => is_array($message) ? $server->handle($message) : null,
            $isBatch ? $payload : [$payload],
        )));

        if ($replies === []) {
            return response('', 202);
        }

        return response()->json($isBatch ? $replies : $replies[0], 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function authorized(Request $request): bool
    {
        $expected = (string) config('dindex.mcp_token');
        if ($expected === '') {
            return false;
        }
        $sent = (string) ($request->header('X-Dindex-Token') ?: $request->bearerToken());

        return hash_equals(hash('sha256', $expected), hash('sha256', $sent));
    }
}
