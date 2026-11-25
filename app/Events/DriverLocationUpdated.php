<?php

namespace App\Events;

use App\Data\Models\Order;
use App\Data\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DriverLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly User $driver,
        public readonly float $latitude,
        public readonly float $longitude,
    ) {
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.'.$this->order->id),
            new PrivateChannel('users.'.$this->order->user_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'driver.location.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->order->id,
            'driver_id' => $this->driver->public_id,
            'latitude' => number_format($this->latitude, 7, '.', ''),
            'longitude' => number_format($this->longitude, 7, '.', ''),
            'updated_at' => now('UTC')->toIso8601String(),
        ];
    }
}
