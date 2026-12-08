<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The offer was taken, cancelled or expired: drivers must drop it from screen. */
class DriverOrderOfferClosed implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param  list<string>  $driverPublicIds */
    public function __construct(
        public readonly string $orderId,
        public readonly array $driverPublicIds,
    ) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return array_map(fn (string $id) => new PrivateChannel('drivers.'.$id), $this->driverPublicIds);
    }

    public function broadcastAs(): string
    {
        return 'driver.order.offer.closed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['type' => 'order_offer_closed', 'order_id' => $this->orderId];
    }
}
