<?php

use App\Data\Models\Order;
use App\Data\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('users.{userId}', function (User $user, int $userId) {
    return (int) $user->id === $userId;
});

Broadcast::channel('drivers.{userId}', function (User $user, int $userId) {
    return (int) $user->id === $userId && $user->isDriver();
});

Broadcast::channel('orders.{orderId}', function (User $user, string $orderId) {
    $order = Order::query()->where('id', strtoupper($orderId))->first();
    if (! $order) {
        return false;
    }

    return (int) $user->id === (int) $order->user_id
        || (int) $user->id === (int) $order->driver_id
        || $user->isAdmin();
});
