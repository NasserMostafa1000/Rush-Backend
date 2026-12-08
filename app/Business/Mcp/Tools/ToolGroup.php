<?php

namespace App\Business\Mcp\Tools;

use App\Business\Exceptions\ApiException;
use App\Data\Models\User;

/**
 * A set of dashboard tools for the agent. Each tool: name, description, JSON-schema
 * properties, required names, whether it only reads, and the code that runs it.
 */
abstract class ToolGroup
{
    /**
     * @return list<array{name: string, description: string, properties: array<string, mixed>, required: list<string>, readOnly: bool, destructive?: bool, run: callable(array, User): mixed}>
     */
    abstract public function tools(): array;

    protected static function tool(string $name, string $description, array $properties, array $required, bool $readOnly, callable $run, bool $destructive = false): array
    {
        return compact('name', 'description', 'properties', 'required', 'readOnly', 'run', 'destructive');
    }

    protected static function str(string $description, ?array $enum = null): array
    {
        return array_filter(['type' => 'string', 'description' => $description, 'enum' => $enum]);
    }

    protected static function int(string $description, int $min = 1, int $max = 100): array
    {
        return ['type' => 'integer', 'description' => $description, 'minimum' => $min, 'maximum' => $max];
    }

    protected static function bool(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    protected static function limit(array $args, int $default = 20): int
    {
        return max(1, min(100, (int) ($args['limit'] ?? $default)));
    }

    protected static function fail(string $message): never
    {
        throw ApiException::make('tool_failed', $message, 422);
    }

    protected static function date(mixed $value): ?string
    {
        return $value ? (string) $value->copy()->timezone('Asia/Dubai')->format('Y-m-d H:i') : null;
    }
}
