<?php

namespace App\Filament\Pages;

use App\Data\Models\DriverWallet;
use App\Data\Models\LoyaltyTransaction;
use App\Data\Models\Order;
use App\Data\Models\OrderDriverDecline;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Support\AutoLabel;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Business reports: profit per service and vehicle, cancellations, driver
 * declines, drivers who owe cash, low ratings and referrals.
 */
class Reports extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.reports';

    /** Days back from today. */
    public int $days = 30;

    public static function getNavigationLabel(): string
    {
        return __('admin.reports.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.overview');
    }

    public function getTitle(): string
    {
        return __('admin.reports.title');
    }

    public function setDays(int $days): void
    {
        $this->days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;
    }

    private function from(): Carbon
    {
        return Carbon::now('UTC')->subDays($this->days)->startOfDay();
    }

    /** @return array<string, mixed> */
    public function getViewData(): array
    {
        return [
            'byService' => $this->profitByServiceAndVehicle(),
            'cancel' => $this->cancellations(),
            'declines' => $this->declines(),
            'debt' => $this->driverDebt(),
            'ratings' => $this->ratings(),
            'referrals' => $this->referrals(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function profitByServiceAndVehicle(): array
    {
        $rows = DB::table('orders as o')
            ->join('services as s', 's.id', '=', 'o.service_id')
            ->leftJoin('order_details as d', function ($j) {
                $j->on('d.order_id', '=', 'o.id')->where('d.position', 1);
            })
            ->leftJoin('service_transportations as t', 't.id', '=', 'd.transportation_id')
            ->where('o.status_id', OrderStatus::DELIVERED)
            ->whereRaw('COALESCE(o.delivered_at, o.ordered_at) >= ?', [$this->from()])
            ->groupBy('s.service_name', 't.code')
            ->selectRaw('s.service_name as service, t.code as vehicle, COUNT(*) as orders,
                SUM(o.total) as revenue,
                SUM(COALESCE(o.app_commission,0) + COALESCE(o.rush_fee,0) - COALESCE(o.discount_amount,0) - COALESCE(o.loyalty_discount_amount,0)) as net,
                SUM(COALESCE(o.driver_earning_amount,0)) as drivers')
            ->orderByDesc('net')
            ->get();

        return $rows->map(fn ($r) => [
            'service' => AutoLabel::value((string) $r->service),
            'vehicle' => $r->vehicle ? AutoLabel::value((string) $r->vehicle) : '—',
            'orders' => (int) $r->orders,
            'revenue' => (float) $r->revenue,
            'net' => (float) $r->net,
            'drivers' => (float) $r->drivers,
        ])->all();
    }

    /** @return array<string, mixed> */
    private function cancellations(): array
    {
        $base = Order::query()->where('ordered_at', '>=', $this->from());
        $total = (clone $base)->count();
        $cancelled = (clone $base)->where('status_id', OrderStatus::CANCELLED);

        $byWho = (clone $cancelled)->selectRaw('COALESCE(cancelled_by, \'unknown\') as who, COUNT(*) as n')
            ->groupBy('who')->orderByDesc('n')->pluck('n', 'who')
            ->mapWithKeys(fn ($n, $who) => [AutoLabel::value((string) $who) => (int) $n])->all();

        $reasons = (clone $cancelled)->whereNotNull('cancellation_reason')
            ->selectRaw('cancellation_reason as reason, COUNT(*) as n')
            ->groupBy('reason')->orderByDesc('n')->limit(6)->get()
            ->map(fn ($r) => ['reason' => (string) $r->reason, 'n' => (int) $r->n])->all();

        $noDriver = (clone $cancelled)->where('cancelled_by', 'system')
            ->where('cancellation_reason', 'like', 'No driver%')->count();
        $count = (clone $cancelled)->count();

        return [
            'total' => $total,
            'cancelled' => $count,
            'rate' => $total > 0 ? round($count * 100 / $total, 1) : 0.0,
            'no_driver' => $noDriver,
            'by_who' => $byWho,
            'reasons' => $reasons,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function declines(): array
    {
        $rows = OrderDriverDecline::query()
            ->where('created_at', '>=', $this->from())
            ->selectRaw('user_id, COUNT(*) as declined')
            ->groupBy('user_id')->orderByDesc('declined')->limit(10)->get();

        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');
        $accepted = Order::query()->whereIn('driver_id', $rows->pluck('user_id'))
            ->where('ordered_at', '>=', $this->from())
            ->selectRaw('driver_id, COUNT(*) as n')->groupBy('driver_id')->pluck('n', 'driver_id');

        return $rows->map(function ($r) use ($users, $accepted) {
            $acc = (int) ($accepted[$r->user_id] ?? 0);
            $dec = (int) $r->declined;

            return [
                'name' => $users[$r->user_id]->name ?? '#'.$r->user_id,
                'phone' => $users[$r->user_id]->phone ?? '',
                'declined' => $dec,
                'accepted' => $acc,
                'rate' => ($acc + $dec) > 0 ? round($acc * 100 / ($acc + $dec)) : 0,
            ];
        })->all();
    }

    /** @return array<string, mixed> */
    private function driverDebt(): array
    {
        $rows = DriverWallet::query()->where('balance', '<', 0)
            ->whereHas('user', fn ($q) => $q->where('user_role_id', UserRole::DRIVER))
            ->with('user:id,name,phone')->orderBy('balance')->limit(15)->get();

        return [
            'total' => (float) DriverWallet::query()->where('balance', '<', 0)->sum('balance'),
            'count' => DriverWallet::query()->where('balance', '<', 0)->count(),
            'rows' => $rows->map(fn ($w) => [
                'name' => $w->user?->name ?? '—',
                'phone' => $w->user?->phone ?? '',
                'balance' => (float) $w->balance,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function ratings(): array
    {
        $low = Order::query()->whereNotNull('rating')->whereNotNull('driver_id')
            ->selectRaw('driver_id, AVG(rating) as avg_rating, COUNT(*) as n')
            ->groupBy('driver_id')->havingRaw('COUNT(*) >= 3')
            ->orderBy('avg_rating')->limit(10)->get();
        $users = User::query()->whereIn('id', $low->pluck('driver_id'))->get()->keyBy('id');

        $recent = Order::query()->where('rating', '<=', 2)->whereNotNull('driver_id')
            ->with('driver:id,name')->latest('updated_at')->limit(8)
            ->get(['id', 'driver_id', 'rating', 'rating_comment', 'updated_at']);

        return [
            'drivers' => $low->map(fn ($r) => [
                'name' => $users[$r->driver_id]->name ?? '#'.$r->driver_id,
                'avg' => round((float) $r->avg_rating, 2),
                'n' => (int) $r->n,
            ])->all(),
            'recent' => $recent->map(fn ($o) => [
                'order' => $o->id,
                'driver' => $o->driver?->name ?? '—',
                'rating' => (int) $o->rating,
                'comment' => (string) ($o->rating_comment ?? ''),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function referrals(): array
    {
        $top = User::query()->whereNotNull('invited_by_user_id')
            ->selectRaw('invited_by_user_id, COUNT(*) as invited')
            ->groupBy('invited_by_user_id')->orderByDesc('invited')->limit(10)->get();
        $inviters = User::query()->whereIn('id', $top->pluck('invited_by_user_id'))->get()->keyBy('id');

        $issued = (int) LoyaltyTransaction::query()->where('points', '>', 0)
            ->where('created_at', '>=', $this->from())->sum('points');
        $redeemed = (int) abs(LoyaltyTransaction::query()->where('points', '<', 0)
            ->where('created_at', '>=', $this->from())->sum('points'));

        return [
            'issued' => $issued,
            'redeemed' => $redeemed,
            'rows' => $top->map(function ($r) use ($inviters) {
                $active = User::query()->where('invited_by_user_id', $r->invited_by_user_id)
                    ->whereHas('orders', fn ($q) => $q->where('status_id', OrderStatus::DELIVERED))->count();

                return [
                    'name' => $inviters[$r->invited_by_user_id]->name ?? '#'.$r->invited_by_user_id,
                    'phone' => $inviters[$r->invited_by_user_id]->phone ?? '',
                    'invited' => (int) $r->invited,
                    'ordered' => $active,
                ];
            })->all(),
        ];
    }
}
