<?php

namespace App\Business\Mcp;

use App\Business\Exceptions\ApiException;
use App\Business\Mcp\Tools\CustomerServiceTools;
use App\Business\Mcp\Tools\CustomerTools;
use App\Business\Mcp\Tools\DriverTools;
use App\Business\Mcp\Tools\OperationsTools;
use App\Business\Mcp\Tools\OrderTools;
use App\Business\Mcp\Tools\OverviewTools;
use App\Business\Services\Dindex\AdminAgentToken;
use App\Business\Services\Dindex\CustomerAgentToken;
use App\Data\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A stateless MCP server (JSON-RPC 2.0) that lets the D-INDEX agent run the Rush dashboard.
 * Only a signed-in admin (verified token in _meta, or a call signed by D-INDEX) can use the tools.
 */
class McpServer
{
    private const PROTOCOL = '2025-06-18';

    /** @var array<string, array>|null */
    private ?array $tools = null;

    public function __construct(
        private readonly OverviewTools $overview,
        private readonly OrderTools $orders,
        private readonly DriverTools $drivers,
        private readonly OperationsTools $operations,
        private readonly CustomerTools $customer,
        private readonly CustomerServiceTools $customerService,
    ) {}

    /** @return array<string, mixed>|null null for notifications (no reply) */
    public function handle(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = (string) ($message['method'] ?? '');
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        if (! array_key_exists('id', $message)) {
            return null;
        }

        return match ($method) {
            'initialize' => $this->result($id, [
                'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::PROTOCOL,
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'Rush Dashboard', 'version' => '1.0.0'],
                'instructions' => 'Rush delivery (UAE). Dashboard admins (customer id rush-admin-…) use the dashboard tools. App customers (customer id rush-user-…) chat from the Rush app and may only use the my_ and rush_ tools, which see their own orders only. Amounts are AED, times are Dubai time. Every change needs the admin to confirm. Scheduled tasks arrive signed with dindex/signature (no dashboard session).',
            ]),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->listTools()]),
            'tools/call' => $this->result($id, $this->call($params, $message)),
            default => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => "Method not found: {$method}"]],
        };
    }

    private function listTools(): array
    {
        return array_values(array_map(fn (array $t): array => [
            'name' => $t['name'],
            'description' => $t['description'],
            'inputSchema' => [
                'type' => 'object',
                'properties' => $t['properties'] === [] ? new \stdClass : $t['properties'],
                'required' => $t['required'],
                'additionalProperties' => false,
            ],
            'annotations' => [
                'readOnlyHint' => $t['readOnly'],
                'destructiveHint' => ! $t['readOnly'] && ($t['destructive'] ?? false),
                'idempotentHint' => $t['readOnly'],
                'openWorldHint' => false,
            ],
        ], $this->tools()));
    }

    private function call(array $params, array $message = []): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        // D-INDEX may put _meta on params (usual) or on the JSON-RPC message root.
        $meta = array_merge(
            is_array($message['_meta'] ?? null) ? $message['_meta'] : [],
            is_array($params['_meta'] ?? null) ? $params['_meta'] : [],
        );
        $tool = $this->tools()[$name] ?? null;
        if ($tool === null) {
            return $this->error("Unknown tool {$name}.");
        }

        // App customers (rush-user-…) only get their own my_/rush_ tools; admins get the rest.
        $isCustomerTool = in_array($name, CustomerTools::names(), true);
        $customerId = is_string($meta['dindex/customer'] ?? null) ? $meta['dindex/customer'] : '';
        if (str_starts_with($customerId, CustomerAgentToken::PREFIX)) {
            if (! $isCustomerTool) {
                return $this->error('This tool is for the Rush dashboard only. Use the my_ tools for their own orders.');
            }
            $admin = CustomerAgentToken::verify(
                is_string($meta['dindex/customer-token'] ?? null) ? $meta['dindex/customer-token'] : null,
                $customerId,
            );
            if ($admin === null) {
                return $this->error('The customer session expired. Ask them to reopen the assistant in the Rush app.');
            }
        } elseif ($isCustomerTool) {
            return $this->error('This tool is for a customer chatting from the Rush app.');
        } else {
            $admin = $this->admin($meta, $name);
        }
        if ($admin === null) {
            Log::warning('dindex.mcp.unauthorized', [
                'tool' => $name,
                'meta_keys' => array_keys($meta),
                'has_signature' => isset($meta['dindex/signature']),
                'has_token' => isset($meta['dindex/customer-token']),
                'initiator' => $meta['dindex/initiator'] ?? null,
                'customer' => $meta['dindex/customer'] ?? null,
            ]);

            return $this->error('Only a Rush admin signed in to the dashboard can use this. Open the AI agent page in the Rush dashboard and try again.');
        }
        foreach ($tool['required'] as $field) {
            if (! array_key_exists($field, $args) || $args[$field] === '' || $args[$field] === null) {
                return $this->error("Missing {$field}.");
            }
        }

        $key = is_string($meta['dindex/idempotency-key'] ?? null) ? 'dindex:mcp:'.$admin->id.':'.$meta['dindex/idempotency-key'] : null;
        if (! $tool['readOnly'] && $key && ($done = Cache::get($key)) !== null) {
            return $done;
        }

        try {
            $result = ($tool['run'])($args, $admin);
        } catch (ApiException $e) {
            return $this->error($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->error('The dashboard could not do this right now. Please try again.');
        }

        $reply = ['content' => [['type' => 'text', 'text' => is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]];
        if (! $tool['readOnly']) {
            Log::info('dindex.mcp.change', ['tool' => $name, 'admin' => $admin->id, 'args' => $args]);
            if ($key) {
                Cache::put($key, $reply, now()->addDay());
            }
        }

        return $reply;
    }

    private function admin(array $meta, string $tool): ?User
    {
        // Prefer the Automation signed call (scheduled_task / payment) — no dashboard session.
        if (filled($meta['dindex/signature'] ?? null)) {
            return AdminAgentToken::adminFromSignedCall($meta, $tool);
        }

        return AdminAgentToken::verify(
            is_string($meta['dindex/customer-token'] ?? null) ? $meta['dindex/customer-token'] : null,
            is_string($meta['dindex/customer'] ?? null) ? $meta['dindex/customer'] : null,
        );
    }

    /** @return array<string, array> */
    private function tools(): array
    {
        if ($this->tools === null) {
            $this->tools = [];
            foreach ([$this->overview, $this->orders, $this->drivers, $this->operations, $this->customer, $this->customerService] as $group) {
                foreach ($group->tools() as $tool) {
                    $this->tools[$tool['name']] = $tool;
                }
            }
        }

        return $this->tools;
    }

    private function error(string $text): array
    {
        return ['isError' => true, 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }
}
