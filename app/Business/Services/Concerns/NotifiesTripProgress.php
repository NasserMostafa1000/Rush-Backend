<?php

namespace App\Business\Services\Concerns;

use App\Business\Support\DriverQueue;
use App\Business\Support\OrderRoute;
use App\Business\Support\PhoneNumber;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;

/**
 * Customer and receiver messages while a driver carries an order.
 */
trait NotifiesTripProgress
{
    public function notifyDriverAccepted(Order $order): void
    {
        $name = trim((string) $order->driver?->name);
        $queue = DriverQueue::infoFor($order);
        if ($queue !== null) {
            $this->notifyCustomer($order, 'driver_assigned', [
                'title_en' => 'Driver assigned — you are in the queue',
                'title_ar' => 'تم تعيين سائق — طلبك في قائمة الانتظار',
                'body_en' => "Your order is #{$queue['position']} in the driver's queue. He heads to your pickup in about {$queue['starts_in_minutes']} min.",
                'body_ar' => "طلبك رقم {$queue['position']} في قائمة انتظار السائق، وسيتوجّه إلى موقع الاستلام بعد {$queue['starts_in_minutes']} دقيقة تقريباً.",
            ], ['driver_id' => $order->driver?->public_id, 'driver_name' => $name, 'queue_position' => (string) $queue['position']]);

            return;
        }
        $this->notifyCustomer($order, 'driver_assigned', [
            'title_en' => 'Driver on the way to pickup',
            'title_ar' => 'السائق في الطريق إلى مكان الاستلام',
            'body_en' => ($name !== '' ? $name : 'A driver')." accepted order {$order->id}.",
            'body_ar' => 'قبل السائق '.($name !== '' ? $name.' ' : '')."الطلب {$order->id}.",
        ], ['driver_id' => $order->driver?->public_id, 'driver_name' => $name]);
    }

    /** The driver finished the order ahead: tell the next customer he is coming. */
    public function notifyQueueAdvanced(int $driverId): void
    {
        $next = DriverQueue::current($driverId);
        if (! $next || (int) $next->status_id !== OrderStatus::DRIVER_ASSIGNED) {
            return;
        }
        $next->loadMissing('driver');
        $this->notifyCustomer($next, 'driver_on_the_way', [
            'title_en' => 'Driver on the way to pickup',
            'title_ar' => 'السائق في الطريق إلى مكان الاستلام',
            'body_en' => "Your turn! The driver is now heading to the pickup of order {$next->id}.",
            'body_ar' => "حان دورك! السائق متجه الآن إلى موقع استلام الطلب {$next->id}.",
        ], ['driver_id' => $next->driver?->public_id]);
    }

    public function notifyNoDriverFound(Order $order): void
    {
        $this->notifyCustomer($order, 'order_cancelled', [
            'title_en' => 'No driver available',
            'title_ar' => 'لا يوجد سائق متاح',
            'body_en' => "No driver accepted order {$order->id} in time, so it was cancelled.",
            'body_ar' => "لم يقبل أي سائق الطلب {$order->id} في الوقت المحدد، فتم إلغاؤه.",
        ]);
    }

    /** @param  array<string, mixed>  $stop */
    public function notifyPickupDone(Order $order, array $stop): void
    {
        $next = OrderRoute::next($order);
        $this->notifyCustomer($order, 'order_picked_up', [
            'title_en' => $stop['total'] > 1 ? "Pickup {$stop['index']} of {$stop['total']} done" : 'Order picked up',
            'title_ar' => $stop['total'] > 1 ? "تم الاستلام {$stop['index']} من {$stop['total']}" : 'تم استلام الطلب',
            'body_en' => "Order {$order->id} was picked up from {$stop['name']}.".$this->headingTo($next, false),
            'body_ar' => "تم استلام الطلب {$order->id} من {$stop['name']}.".$this->headingTo($next, true),
        ]);
    }

    /** @param  array<string, mixed>  $stop */
    public function notifyDropoffDone(Order $order, array $stop): void
    {
        // The last drop-off already sends "Order delivered" with the status change.
        if ((int) $order->status_id !== OrderStatus::DELIVERED) {
            $next = OrderRoute::next($order);
            $this->notifyCustomer($order, 'order_stop_delivered', [
                'title_en' => "Delivery {$stop['index']} of {$stop['total']} done",
                'title_ar' => "تم التسليم {$stop['index']} من {$stop['total']}",
                'body_en' => "Order {$order->id} was delivered to {$stop['name']}.".$this->headingTo($next, false),
                'body_ar' => "تم تسليم الطلب {$order->id} إلى {$stop['name']}.".$this->headingTo($next, true),
            ]);
        }

        $receiver = $this->receiverAccount($order, (string) $stop['phone']);
        if ($receiver) {
            $sender = trim((string) $order->user?->name);
            $this->push($receiver, [
                'title_en' => 'Package delivered',
                'title_ar' => 'تم تسليم شحنتك',
                'body_en' => 'Your package'.($sender !== '' ? " from {$sender}" : '').' was delivered.',
                'body_ar' => 'تم تسليم الشحنة'.($sender !== '' ? " المرسلة من {$sender}" : '').'.',
                // No route: the receiver does not own the order.
                'data' => ['type' => 'package_received', 'category' => 'Orders'],
            ]);
        }
    }

    /** @param  array<string, mixed>|null  $next */
    private function headingTo(?array $next, bool $arabic): string
    {
        if ($next === null) {
            return '';
        }
        if ($next['type'] === 'pickup') {
            return $arabic ? " السائق متجه إلى الاستلام {$next['index']} من {$next['total']}." : " Heading to pickup {$next['index']} of {$next['total']}.";
        }

        return $arabic ? " السائق متجه إلى {$next['name']}." : " Heading to {$next['name']}.";
    }

    /** Receivers are only a name and phone; message those who have a Rush account. */
    private function receiverAccount(Order $order, string $phone): ?User
    {
        $digits = PhoneNumber::uae($phone);
        if (strlen($digits) < 9) {
            return null;
        }

        return User::query()
            ->whereIn('phone', [$digits, '+'.$digits])
            ->whereIn('user_role_id', [UserRole::PERSONAL, UserRole::STORE])
            ->where('id', '!=', $order->user_id)
            ->first();
    }

    private function notifyCustomer(Order $order, string $type, array $text, array $data = []): void
    {
        $customer = User::query()->find($order->user_id);
        if ($customer) {
            $this->push($customer, $text + [
                'route' => '/orders/'.$order->id,
                'data' => ['type' => $type, 'order_id' => $order->id] + $data,
            ]);
        }
    }
}
