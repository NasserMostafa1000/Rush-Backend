<?php

namespace App\Jobs;

use App\Business\Services\Dindex\DriverDocumentCheck;
use App\Data\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Checks one driver's documents in the background (used by the bulk action). */
class CheckDriverDocumentsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 240;

    public function __construct(public int $driverId, public bool $applyDecision = false) {}

    public function handle(DriverDocumentCheck $check): void
    {
        $driver = User::query()->with(['driverProfile', 'driverVehicles'])->find($this->driverId);
        if (! $driver) {
            return;
        }
        try {
            $check->run($driver, $this->applyDecision);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
