<?php

namespace App\Events;

use App\Data\Models\Order;
use App\Data\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DriverOrderOfferCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly User $driver,
        public readonly Order $order,
        public readonly array $payload = [],
    ) {
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.'.$this->driver->id),
            new PrivateChannel('drivers.'.$this->driver->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'driver.order.offer';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return array_merge([
            'type' => 'new_order_offer',
            'order_id' => $this->order->id,
        ], $this->payload);
    }
}
