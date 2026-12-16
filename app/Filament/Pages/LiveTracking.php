<?php

namespace App\Filament\Pages;

use App\Business\Services\NotificationService;
use App\Business\Services\RoadDistanceService;
use App\Business\Support\DriverQueue;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Filament\Resources\OrderResource;
use App\Filament\Support\AutoLabel;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Live map of every driver on the road: where they are, the road to their
 * next stop, and the shipments they carry (current one first).
 */
class LiveTracking extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-map';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.live-tracking';

    public static function getNavigationLabel(): string
    {
        return __('admin.live.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.live.title');
    }

    /**
     * Called by the map every few seconds. Two queries in total, whatever the
     * number of drivers, and no Google calls (roads are asked for on select).
     */
    public function snapshot(): array
    {
        $profiles = DriverProfile::query()
            ->with('user')
            ->whereNotNull('last_latitude')
            ->whereNotNull('last_longitude')
            ->where(function ($q) {
                $q->where('is_online', true)
                    ->orWhereIn('user_id', Order::query()
                        ->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP])
                        ->whereNotNull('driver_id')
                        ->select('driver_id'));
            })
            ->get();

        $ids = $profiles->pluck('user_id')->all();
        $vehicles = DriverVehicle::query()->with('transportation')
            ->whereIn('user_id', $ids)->where('is_current', true)->get()->keyBy('user_id');
        $orders = Order::query()
            ->with(['user', 'details' => fn ($q) => $q->orderBy('position')])
            ->whereIn('driver_id', $ids)
            ->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP])
            ->orderByRaw('coalesce(queue_position, 0)')
            ->orderBy('ordered_at')
            ->get()
            ->groupBy('driver_id');
        $stats = Order::query()
            ->whereIn('driver_id', $ids)
            ->where('status_id', OrderStatus::DELIVERED)
            ->groupBy('driver_id')
            ->selectRaw('driver_id, count(*) as delivered, avg(rating) as rating, count(rating) as ratings')
            ->get()->keyBy('driver_id');

        $drivers = [];
        foreach ($profiles as $p) {
            if (! $p->user instanceof User) {
                continue;
            }
            $drivers[] = $this->presentDriver($p->user, $p, $vehicles->get($p->user_id), $orders->get($p->user_id, collect()), $stats->get($p->user_id));
        }

        return ['drivers' => $drivers, 'at' => now('Asia/Dubai')->format('H:i:s')];
    }

    /** Road for one driver's current trip — only when the admin selects them. */
    public function roadFor(int $userId): ?array
    {
        $p = DriverProfile::query()->where('user_id', $userId)->first();
        $order = DriverQueue::active($userId)->first();
        if (! $p || ! $order || $p->last_latitude === null) {
            return null;
        }
        $vehicle = DriverVehicle::query()->with('transportation')
            ->where('user_id', $userId)->where('is_current', true)->first();
        $order->load(['details' => fn ($q) => $q->orderBy('position')]);

        return $this->routeFor($order, (float) $p->last_latitude, (float) $p->last_longitude,
            ($vehicle?->transportation?->code ?? 'motorcycle') === 'motorcycle', true);
    }
    public function notifyDriver(int $userId, string $title, string $body): void
    {
        $title = trim($title);
        $body = trim($body);
        $driver = User::query()->find($userId);
        if (! $driver || $title === '' || $body === '') {
            Notification::make()->title(__('admin.live.notify_missing'))->danger()->send();

            return;
        }
        app(NotificationService::class)->push($driver, [
            'title_en' => $title,
            'title_ar' => $title,
            'body_en' => $body,
            'body_ar' => $body,
            'route' => '/home',
            'data' => ['type' => 'admin_message'],
        ]);
        Notification::make()->title(__('admin.live.notify_sent'))->success()->send();
    }

    private function presentDriver(User $user, DriverProfile $p, ?DriverVehicle $vehicle, $orders, $stat = null): array
    {
        $lat = (float) $p->last_latitude;
        $lng = (float) $p->last_longitude;
        $type = $vehicle?->transportation?->code ?? 'motorcycle';

        $presented = [];
        $route = null;
        foreach ($orders->values() as $i => $order) {
            $presented[] = $this->presentOrder($order, $i === 0);
            if ($i === 0) {
                $route = $this->routeFor($order, $lat, $lng, $type === 'motorcycle', false);
            }
        }

        return [
            'id' => $user->id,
            'name' => $user->name ?: '—',
            'phone' => $user->phone ?: '—',
            'email' => $user->email ?: '—',
            'online' => (bool) $p->is_online,
            'last_seen' => $p->last_online_at?->timezone('Asia/Dubai')->diffForHumans(),
            'lat' => $lat,
            'lng' => $lng,
            'vehicle' => $type,
            'vehicle_label' => AutoLabel::value($type),
            'vehicle_text' => trim(($vehicle?->model ?? '').' · '.($vehicle?->color ? AutoLabel::value((string) $vehicle->color) : '').' · '.($vehicle?->plate_number ?? ''), ' ·'),
            'profile_url' => \App\Filament\Resources\DriverResource::getUrl('view', ['record' => $user->id]),
            'delivered' => (int) ($stat->delivered ?? 0),
            'rating' => isset($stat->ratings) && (int) $stat->ratings > 0 ? number_format((float) $stat->rating, 1).' ★ ('.(int) $stat->ratings.')' : null,
            'area' => $p->service_area ?: null,
            'route' => $route,
            'orders' => $presented,
        ];
    }

    private function presentOrder(Order $order, bool $current): array
    {
        $collect = 0.0;
        $stops = [];
        foreach ($order->details as $d) {
            $collect += (float) ($d->collect_amount ?? 0);
            $stops[] = [
                'pickup' => $d->pickup_address ?: '—',
                'dropoff' => $d->dropoff_address ?: '—',
                'sender' => trim(($d->sender_name ?? '').' · '.($d->sender_phone ?? ''), ' ·') ?: '—',
                'receiver' => trim(($d->receiver_name ?? '').' · '.($d->receiver_phone ?? ''), ' ·') ?: '—',
                'package' => trim(($d->inside_the_package ?? '').($d->package_size ? ' · '.AutoLabel::value($d->package_size) : ''), ' ·') ?: '—',
                'pickup_notes' => $d->pickup_notes,
                'dropoff_notes' => $d->dropoff_notes,
                'collect' => (float) ($d->collect_amount ?? 0) > 0 ? number_format((float) $d->collect_amount, 2).' AED' : null,
                'delivered' => $d->delivered_at !== null,
                'pickup_lat' => (float) $d->pickup_latitude,
                'pickup_lng' => (float) $d->pickup_longitude,
                'dropoff_lat' => (float) $d->dropoff_latitude,
                'dropoff_lng' => (float) $d->dropoff_longitude,
            ];
        }

        $payer = $order->payer === 'receiver' ? __('admin.values.receiver') : __('admin.values.sender');

        return [
            'id' => $order->id,
            'url' => OrderResource::getUrl('view', ['record' => $order->id]),
            'current' => $current,
            'status' => __('admin.order_status.'.OrderStatus::codeFromId((int) $order->status_id)),
            'picked_up' => (int) $order->status_id === OrderStatus::PICKED_UP,
            'customer' => trim(($order->user?->name ?? '').' · '.($order->user?->phone ?? ''), ' ·') ?: '—',
            'customer_email' => $order->user?->email ?: null,
            'payment' => AutoLabel::value((string) $order->payment_method),
            'payer' => $payer,
            'total' => number_format((float) $order->total, 2).' AED',
            'cash' => $order->payment_method === 'cash' ? number_format((float) $order->total, 2).' AED' : null,
            'goods' => $collect > 0 ? number_format($collect, 2).' AED' : null,
            'stops' => $stops,
        ];
    }

    /** Road from the driver to the stops still ahead (encoded polyline). */
    private function routeFor(Order $order, float $lat, float $lng, bool $twoWheeler, bool $askRoad): ?array
    {
        // ~100 m rounding keeps the routes cache useful while drivers move.
        $points = [[round($lat, 3), round($lng, 3)]];
        $pickedUp = (int) $order->status_id === OrderStatus::PICKED_UP;
        foreach ($order->details as $d) {
            if (! $pickedUp) {
                $points[] = [(float) $d->pickup_latitude, (float) $d->pickup_longitude];
            }
        }
        foreach ($order->details as $d) {
            if ($d->delivered_at === null) {
                $points[] = [(float) $d->dropoff_latitude, (float) $d->dropoff_longitude];
            }
        }
        $points = array_values(array_unique($points, SORT_REGULAR));
        if (count($points) < 2) {
            return null;
        }

        if (! $askRoad) {
            $cached = \Illuminate\Support\Facades\Cache::get('live:route:'.$order->id);

            return ['polyline' => $cached['road']['polyline'] ?? null, 'points' => $points,
                'km' => isset($cached['road']['meters']) ? round($cached['road']['meters'] / 1000, 1) : null];
        }

        // Re-ask Google at most every 2 minutes per order, or after the driver
        // moved ~300 m, so an open map does not bill a route every 15 s.
        $key = 'live:route:'.$order->id;
        $cached = \Illuminate\Support\Facades\Cache::get($key);
        if (is_array($cached) && count($cached['points']) === count($points)
            && abs($cached['points'][0][0] - $points[0][0]) < 0.003
            && abs($cached['points'][0][1] - $points[0][1]) < 0.003) {
            $road = $cached['road'];
        } else {
            $road = app(RoadDistanceService::class)->route($points, $twoWheeler);
            \Illuminate\Support\Facades\Cache::put($key, ['points' => $points, 'road' => $road], now()->addMinutes(2));
        }

        return [
            'polyline' => $road['polyline'] ?? null,
            'points' => $points,
            'km' => isset($road['meters']) ? round($road['meters'] / 1000, 1) : null,
        ];
    }
}
