<?php

namespace App\Console\Commands;

use App\Business\Services\DriverService;
use Illuminate\Console\Command;

class PurgeAbandonedIdDraftsCommand extends Command
{
    protected $signature = 'rush:purge-draft-id-docs {--hours=2 : Hours after draft upload before purge}';

    protected $description = 'Delete national ID draft images for incomplete driver registrations older than N hours';

    public function handle(DriverService $drivers): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $result = $drivers->purgeAbandonedIdDrafts($hours);
        $this->info('purged='.$result['purged'].' hours='.$hours);

        return self::SUCCESS;
    }
}
