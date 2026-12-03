<?php

namespace App\Console\Commands;

use App\Business\Cache\CacheInvalidationOutbox;
use App\Business\Cache\CacheManager;
use Illuminate\Console\Command;

class DrainCacheOutboxCommand extends Command
{
    protected $signature = 'rush:cache-outbox-drain {--limit=100}';

    protected $description = 'Process transactional cache invalidation outbox';

    public function handle(CacheManager $cache): int
    {
        $n = CacheInvalidationOutbox::drain(
            $cache,
            (int) $this->option('limit'),
        );
        $this->info("Processed {$n} outbox row(s).");

        return self::SUCCESS;
    }
}
