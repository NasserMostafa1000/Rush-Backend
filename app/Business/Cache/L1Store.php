<?php

namespace App\Business\Cache;

/**
 * L1 in-process / APCu store. Shared across FPM workers only when APCu is enabled.
 */
class L1Store
{
    /** @var array<string, array{0: int, 1: mixed}> */
    private static array $memory = [];

    public function __construct(
        private readonly string $prefix = 'rush:l1:',
        private readonly string $driver = 'array',
    ) {
    }

    public function get(string $key): mixed
    {
        $full = $this->prefix.$key;

        if ($this->driver === 'apcu' && function_exists('apcu_fetch')) {
            $ok = false;
            $value = apcu_fetch($full, $ok);

            return $ok ? $value : null;
        }

        if (! array_key_exists($full, self::$memory)) {
            return null;
        }

        [$expiresAt, $value] = self::$memory[$full];
        if ($expiresAt !== 0 && $expiresAt < time()) {
            unset(self::$memory[$full]);

            return null;
        }

        return $value;
    }

    public function put(string $key, mixed $value, int $ttl): void
    {
        $full = $this->prefix.$key;
        $ttl = max(1, $ttl);

        if ($this->driver === 'apcu' && function_exists('apcu_store')) {
            apcu_store($full, $value, $ttl);

            return;
        }

        self::$memory[$full] = [time() + $ttl, $value];
    }

    public function forget(string $key): void
    {
        $full = $this->prefix.$key;

        if ($this->driver === 'apcu' && function_exists('apcu_delete')) {
            apcu_delete($full);
        }

        unset(self::$memory[$full]);
    }

    public function flush(): void
    {
        if ($this->driver === 'apcu' && function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
        self::$memory = [];
    }

    /** @internal */
    public static function flushMemory(): void
    {
        self::$memory = [];
    }
}
