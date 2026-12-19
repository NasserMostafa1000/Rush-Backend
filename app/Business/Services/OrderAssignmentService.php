<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Business\Support\DriverQueue;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderDriverDecline;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The admin gives an order to a chosen driver (or moves it to another
 * driver) from the dashboard. The driver is told by push notification even
 * when offline; the order then waits in his orders list.
 */
class OrderAssignmentService
{
    /** Orders that can still change hands (the package is not with a driver yet). */
    public const ASSIGNABLE = [OrderStatus::AWAITING_DRIVER, OrderStatus::DRIVER_ASSIGNED];

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PaymentService $payments,
    ) {}

    public static function canAssign(Order $order): bool
    {
        return in_array((int) $order->status_id, self::ASSIGNABLE, true);
    }

    /**
     * Approved drivers whose current vehicle fits the order, searched by name
     * or phone.
     */
    public function eligibleDrivers(Order $order, string $search = '', int $limit = 50): Builder
    {
        $transportIds = OrderDetail::query()
            ->where('order_id', $order->id)
            ->pluck('transportation_id')
            ->filter()
            ->unique()
            ->all();

        $search = trim($search);
        $digits = preg_replace('/\D+/', '', $search) ?? '';

        return User::query()
            ->with('driverProfile')
            ->where('user_role_id', UserRole::DRIVER)
            ->whereHas('driverProfile', fn ($q) => $q->where('verification_status', DriverProfile::STATUS_APPROVED))
            ->when($transportIds !== [], fn ($q) => $q->whereIn('id', DriverVehicle::query()
                ->where('is_current', true)
                ->whereIn('service_transportation_id', $transportIds)
                ->select('user_id')))
            ->when($order->driver_id, fn ($q) => $q->where('id', '!=', $order->driver_id))
            ->when($search !== '', function ($q) use ($search, $digits) {
                $q->where(function ($q) use ($search, $digits) {
                    $q->where('name', 'like', '%'.$search.'%');
                    if (strlen($digits) >= 3) {
                        $q->orWhere('phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->orderBy('name')
            ->limit($limit);
    }

    /** Give the order to $driver. Returns the fresh order. */
    public function assign(string $orderId, User $driver, ?User $admin = null): Order
    {
        $previousDriverId = null;
        $wasCurrent = false;

        $order = DB::transaction(function () use ($orderId, $driver, &$previousDriverId, &$wasCurrent) {
            DriverProfile::query()->where('user_id', $driver->id)->lockForUpdate()->first();
            $order = Order::query()->where('id', strtoupper($orderId))->lockForUpdate()->first();
            if (! $order) {
                throw ApiException::make('not_found', 'Order not found.', 404);
            }
            if (! self::canAssign($order)) {
                throw ApiException::make('order_not_assignable', __('admin.assign.not_assignable'), 422);
            }
            if ((int) $order->driver_id === (int) $driver->id) {
                throw ApiException::make('same_driver', __('admin.assign.same_driver'), 422);
            }

            $profile = $driver->driverProfile;
            if ((int) $driver->user_role_id !== UserRole::DRIVER
                || ! $profile
                || $profile->verification_status !== DriverProfile::STATUS_APPROVED) {
                throw ApiException::make('driver_not_verified', __('admin.assign.not_approved'), 422);
            }

            $transportationId = DriverVehicle::query()
                ->where('user_id', $driver->id)
                ->where('is_current', true)
                ->value('service_transportation_id');
            if (! $transportationId || ! $order->details()->where('transportation_id', $transportationId)->exists()) {
                throw ApiException::make('transportation_mismatch', __('admin.assign.vehicle_mismatch'), 422);
            }
            if (! DriverQueue::canTake($driver, $order)) {
                throw ApiException::make('driver_busy', __('admin.assign.driver_busy'), 409);
            }

            $previousDriverId = $order->driver_id ? (int) $order->driver_id : null;
            $wasCurrent = $previousDriverId !== null && DriverQueue::isCurrent($order);

            // A new driver starts the trip from scratch.
            OrderDetail::query()->where('order_id', $order->id)->update([
                'pickup_arrived_at' => null,
                'dropoff_arrived_at' => null,
            ]);
            OrderDriverDecline::query()
                ->where('order_id', $order->id)
                ->where('user_id', $driver->id)
                ->delete();

            $order->forceFill([
                'driver_id' => $driver->id,
                'queue_position' => DriverQueue::nextPosition((int) $driver->id),
                'dropoff_wait_started_at' => null,
            ])->save();

            $note = 'Assigned by admin to '.($driver->name ?: $driver->phone);
            if ((int) $order->status_id === OrderStatus::AWAITING_DRIVER) {
                $this->payments->transitionOrder($order, OrderStatus::DRIVER_ASSIGNED, $note);
            } else {
                OrderStatusEvent::query()->create([
                    'order_id' => $order->id,
                    'status_id' => OrderStatus::DRIVER_ASSIGNED,
                    'note' => 'Reassigned by admin to '.($driver->name ?: $driver->phone),
                    'occurred_at' => now('UTC'),
                ]);
                $this->payments->announceOrder($order);
            }

            return $order->fresh(['driver', 'details']);
        });

        $this->notifyNewDriver($driver, $order);
        if ($previousDriverId) {
            $previous = User::query()->find($previousDriverId);
            if ($previous) {
                $this->notifyRemovedDriver($previous, $order);
            }
            if ($wasCurrent) {
                // The old driver's next order becomes live: tell that customer.
                $this->safely(fn () => $this->notifications->notifyQueueAdvanced($previousDriverId));
            }
        }
        $this->safely(fn () => $this->notifications->notifyDriverAccepted($order));

        return $order;
    }

    private function notifyNewDriver(User $driver, Order $order): void
    {
        $this->safely(fn () => $this->notifications->push($driver, [
            'title_en' => 'New order assigned to you',
            'title_ar' => 'تم إسناد طلب جديد إليك',
            'body_en' => "The admin assigned order {$order->id} to you. Open the app to start it.",
            'body_ar' => "أسند إليك المسؤول الطلب {$order->id}. افتح التطبيق للبدء فيه.",
            'route' => '/orders',
            'data' => [
                'type' => 'order_assigned_by_admin',
                'category' => 'Orders',
                'order_id' => $order->id,
            ],
        ]));
    }

    private function notifyRemovedDriver(User $driver, Order $order): void
    {
        $this->safely(fn () => $this->notifications->push($driver, [
            'title_en' => 'Order moved to another driver',
            'title_ar' => 'تم نقل الطلب إلى سائق آخر',
            'body_en' => "The admin moved order {$order->id} to another driver.",
            'body_ar' => "نقل المسؤول الطلب {$order->id} إلى سائق آخر.",
            'route' => '/orders',
            'data' => [
                'type' => 'order_unassigned',
                'category' => 'Orders',
                'order_id' => $order->id,
            ],
        ]));
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
