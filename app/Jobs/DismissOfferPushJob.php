<?php

namespace App\Jobs;

use App\Business\Services\FcmPushService;
use App\Data\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Removes a closed offer from the notification tray of drivers with the app in background. */
class DismissOfferPushJob implements ShouldQueue
{
    use Queueable;

    /** @param  list<int>  $driverIds */
    public function __construct(
        public readonly string $orderId,
        public readonly array $driverIds,
    ) {}

    public function handle(FcmPushService $fcm): void
    {
        foreach (User::query()->whereIn('id', $this->driverIds)->get() as $driver) {
            $fcm->sendToUser($driver, [
                'title' => '',
                'body' => '',
                'silent' => true,
                'data' => ['type' => 'order_offer_closed', 'order_id' => $this->orderId],
            ]);
        }
    }
}
