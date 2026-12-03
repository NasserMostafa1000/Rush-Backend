<?php

namespace App\Business\Services\Concerns;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;

/**
 * Driver earnings dashboard.
 */
trait BuildsDriverEarnings
{
    /**
     * Driver earnings dashboard — supports Today / 7d / Month chart buckets.
     *
     * @return array{earnings: array}
     */
    public function earnings(User $driver, ?string $period = '7d'): array
    {
        $this->assertDriver($driver);

        $period = strtolower((string) $period);
        if (! in_array($period, ['today', '7d', 'month'], true)) {
            $period = '7d';
        }

        $settings = $this->driverEarnings->current();
        $perDelivery = (float) $settings['earnings_per_delivery'];
        $tz = 'Asia/Dubai';
        $now = now($tz);

        [$from, $to, $bucketDays] = match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 1],
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay(), max(1, (int) $now->day)],
            default => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay(), 7],
        };

        $deliveredAll = Order::query()
            ->where('driver_id', $driver->id)
            ->where('status_id', OrderStatus::DELIVERED);

        $countAll = (clone $deliveredAll)->count();
        $tipsAll = (float) (clone $deliveredAll)->sum('tip_amount');
        $snapshottedAll = (float) (clone $deliveredAll)->whereNotNull('driver_earning_amount')->sum('driver_earning_amount');
        $legacyAll = (clone $deliveredAll)->whereNull('driver_earning_amount')->count();
        $lifetimeNet = $snapshottedAll + ($legacyAll * $perDelivery) + $tipsAll;

        $periodOrders = Order::query()
            ->where('driver_id', $driver->id)
            ->where('status_id', OrderStatus::DELIVERED)
            ->whereRaw('COALESCE(delivered_at, ordered_at, created_at) >= ?', [$from->clone()->utc()])
            ->whereRaw('COALESCE(delivered_at, ordered_at, created_at) <= ?', [$to->clone()->utc()])
            ->get(['id', 'driver_earning_amount', 'tip_amount', 'delivered_at', 'ordered_at', 'created_at']);

        $periodTips = 0.0;
        $periodDelivery = 0.0;
        $daily = [];
        for ($i = 0; $i < $bucketDays; $i++) {
            $day = $from->copy()->addDays($i)->startOfDay();
            $key = $day->toDateString();
            $daily[$key] = [
                'date' => $key,
                'label' => $period === 'today' ? 'Today' : $day->format('D'),
                'amount' => 0.0,
                'trips' => 0,
            ];
        }

        foreach ($periodOrders as $order) {
            $at = ($order->delivered_at ?? $order->ordered_at ?? $order->created_at)?->copy()->timezone($tz);
            if (! $at) {
                continue;
            }
            $key = $at->toDateString();
            if (! isset($daily[$key])) {
                continue;
            }
            $earning = $order->driver_earning_amount !== null
                ? (float) $order->driver_earning_amount
                : $perDelivery;
            $tip = (float) ($order->tip_amount ?? 0);
            $periodDelivery += $earning;
            $periodTips += $tip;
            $daily[$key]['amount'] += $earning + $tip;
            $daily[$key]['trips']++;
        }

        $series = array_values(array_map(static function (array $row) {
            return [
                'date' => $row['date'],
                'label' => $row['label'],
                'amount' => number_format($row['amount'], 2, '.', ''),
                'trips' => $row['trips'],
            ];
        }, $daily));

        $periodNet = $periodDelivery + $periodTips;
        $wallet = $this->wallets->ensureWallet($driver);
        $available = max(0, round((float) $wallet->balance - (float) $wallet->pending_payout, 2));
        $withdrawn = (float) \App\Data\Models\DriverPayoutRequest::query()
            ->where('user_id', $driver->id)
            ->where('status', \App\Data\Models\DriverPayoutRequest::STATUS_PAID)
            ->sum('amount');

        $active = Order::query()
            ->where('driver_id', $driver->id)
            ->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP])
            ->count();

        return [
            'earnings' => [
                'period' => $period,
                'period_from' => $from->toDateString(),
                'period_to' => $to->toDateString(),
                'period_label' => match ($period) {
                    'today' => strtoupper($now->format('d M Y')).' · NET',
                    'month' => strtoupper($from->format('d M')).'–'.strtoupper($to->format('d M Y')).' · NET',
                    default => strtoupper($from->format('d M')).'–'.strtoupper($to->format('d M Y')).' · NET',
                },
                'trips' => $periodOrders->count(),
                'period_net' => number_format($periodNet, 2, '.', ''),
                'series' => $series,
                'delivered_orders' => $countAll,
                'active_orders' => $active,
                'earnings_per_delivery' => $settings['earnings_per_delivery'],
                'total_delivery_earnings' => number_format($snapshottedAll + ($legacyAll * $perDelivery), 2, '.', ''),
                'total_tips' => number_format($tipsAll, 2, '.', ''),
                'total_earnings' => number_format($lifetimeNet, 2, '.', ''),
                'available_balance' => number_format($available, 2, '.', ''),
                'withdrawn_amount' => number_format($withdrawn, 2, '.', ''),
                'pending_payout' => number_format((float) $wallet->pending_payout, 2, '.', ''),
                'currency' => strtoupper((string) ($settings['currency'] ?? 'AED')),
            ],
        ];
    }
}
