<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Business\Support\TripRules;
use App\Data\Models\DriverPayoutRequest;
use App\Data\Models\DriverWallet;
use App\Data\Models\DriverWalletTransaction;
use App\Data\Models\Order;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

class DriverWalletService
{
    public function ensureWallet(User $driver): DriverWallet
    {
        return DriverWallet::query()->firstOrCreate(
            ['user_id' => $driver->id],
            ['balance' => 0, 'pending_payout' => 0],
        );
    }

    /**
     * Settle a delivered order with the app commission (default AED 5):
     * - cash: the driver keeps the cash, the wallet is debited the commission
     *   (may go negative = driver owes the app);
     * - online: the wallet is credited order total − commission − rush fee.
 * Rush In Minutes fee (if any) is kept by the app like the commission.
     */
    public function creditDelivery(User $driver, Order $order): void
    {
        $total = (float) ($order->total ?? 0);
        $commission = (float) ($order->app_commission ?? TripRules::appCommission());
        $rushFee = (float) ($order->rush_fee ?? 0);

        DB::transaction(function () use ($driver, $order, $total, $commission, $rushFee) {
            $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->first();
            if (! $wallet) {
                $wallet = $this->ensureWallet($driver);
                $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->firstOrFail();
            }

            if ($order->payment_method === 'cash') {
                if ($commission > 0) {
                    $this->debitLocked($wallet, $commission, 'app_commission', $order->id, 'App commission (cash order)');
                }
                if ($rushFee > 0) {
                    $this->debitLocked($wallet, $rushFee, 'rush_fee', $order->id, 'Rush In Minutes fee (cash order)');
                }

                return;
            }
            $net = round($total - $commission - $rushFee, 2);
            if ($net > 0) {
                $this->creditLocked($wallet, $net, 'delivery_earning', $order->id, 'Order total minus app commission and rush fee');
            } elseif ($net < 0) {
                $this->debitLocked($wallet, -$net, 'app_commission', $order->id, 'App commission');
            }
        });
    }

    /**
     * Goods value the driver collected from receivers on the sender's behalf:
     * debited in full from the driver, credited in full to the sender.
     */
    public function settleGoods(User $driver, User $sender, float $amount, string $orderId): void
    {
        if ($amount <= 0) {
            return;
        }
        $this->ensureWallet($driver);
        $this->ensureWallet($sender);

        DB::transaction(function () use ($driver, $sender, $amount, $orderId) {
            // Lock both rows in a stable order to avoid deadlocks.
            $wallets = DriverWallet::query()
                ->whereIn('user_id', [$driver->id, $sender->id])
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');
            $this->debitLocked($wallets[$driver->id], $amount, 'goods_collected', $orderId, 'Goods value collected from receiver');
            $this->creditLocked($wallets[$sender->id], $amount, 'goods_payment', $orderId, 'Goods value collected by the driver');
        });
    }

    private function debitLocked(DriverWallet $wallet, float $amount, string $category, ?string $orderId, string $note): void
    {
        $newBalance = round((float) $wallet->balance - $amount, 2);
        $wallet->forceFill(['balance' => $newBalance])->save();

        DriverWalletTransaction::query()->create([
            'user_id' => $wallet->user_id,
            'type' => 'debit',
            'category' => $category,
            'amount' => $amount,
            'balance_after' => $newBalance,
            'order_id' => $orderId,
            'note' => $note,
        ]);
    }

    /** Credit a one-off amount (e.g. return fee after driver cancel at dropoff). */
    public function creditMisc(User $driver, float $amount, string $category, ?string $orderId, string $note): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($driver, $amount, $category, $orderId, $note) {
            $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->first();
            if (! $wallet) {
                $wallet = $this->ensureWallet($driver);
                $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->firstOrFail();
            }
            $this->creditLocked($wallet, $amount, $category, $orderId, $note);
        });
    }

    /**
     * @return array{wallet: array, transactions: list<array>}
     */
    public function dashboard(User $driver): array
    {
        $wallet = $this->ensureWallet($driver);
        $transactions = DriverWalletTransaction::query()
            ->where('user_id', $driver->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (DriverWalletTransaction $t) => $this->presentTransaction($t))
            ->values()
            ->all();

        $payouts = DriverPayoutRequest::query()
            ->where('user_id', $driver->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (DriverPayoutRequest $p) => $this->presentPayout($p))
            ->values()
            ->all();

        return [
            'wallet' => $this->presentWallet($wallet),
            'transactions' => $transactions,
            'payout_requests' => $payouts,
        ];
    }

    /**
     * @return array{payout: array}
     */
    public function requestPayout(User $driver, float $amount, ?string $method = null): array
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw ApiException::make('amount_invalid', 'amount must be greater than 0.', 422);
        }

        return DB::transaction(function () use ($driver, $amount, $method) {
            $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->first();
            if (! $wallet) {
                $wallet = $this->ensureWallet($driver);
                $wallet = DriverWallet::query()->where('user_id', $driver->id)->lockForUpdate()->firstOrFail();
            }

            $available = (float) $wallet->balance - (float) $wallet->pending_payout;
            if ($amount > $available + 0.00001) {
                throw ApiException::make('insufficient_balance', 'Requested amount exceeds available balance.', 422, [
                    'available' => number_format($available, 2, '.', ''),
                ]);
            }

            $wallet->forceFill([
                'pending_payout' => round((float) $wallet->pending_payout + $amount, 2),
            ])->save();

            $payout = DriverPayoutRequest::query()->create([
                'id' => $this->uniquePayoutId(),
                'user_id' => $driver->id,
                'amount' => $amount,
                'status' => DriverPayoutRequest::STATUS_PENDING,
                'method' => $method ?: 'bank',
            ]);

            return ['payout' => $this->presentPayout($payout)];
        });
    }

    /**
     * @param  array{status: string, admin_note?: ?string}  $data
     * @return array{payout: array}
     */
    public function processPayout(string $payoutId, array $data): array
    {
        $status = $data['status'];
        if (! in_array($status, DriverPayoutRequest::STATUSES, true)) {
            throw ApiException::make('status_invalid', 'Invalid payout status.', 422);
        }

        return DB::transaction(function () use ($payoutId, $status, $data) {
            $payout = DriverPayoutRequest::query()->where('id', strtoupper($payoutId))->lockForUpdate()->first();
            if (! $payout) {
                throw ApiException::make('not_found', 'Payout request not found.', 404);
            }
            if ($payout->status !== DriverPayoutRequest::STATUS_PENDING && $status !== DriverPayoutRequest::STATUS_PAID) {
                throw ApiException::make('already_processed', 'Payout is not pending.', 422);
            }

            $wallet = DriverWallet::query()->where('user_id', $payout->user_id)->lockForUpdate()->firstOrFail();
            $amount = (float) $payout->amount;

            if ($status === DriverPayoutRequest::STATUS_REJECTED) {
                $wallet->forceFill([
                    'pending_payout' => max(0, round((float) $wallet->pending_payout - $amount, 2)),
                ])->save();
            } elseif ($status === DriverPayoutRequest::STATUS_PAID || $status === DriverPayoutRequest::STATUS_APPROVED) {
                // Approved then paid: debit balance and clear pending on paid/approved.
                if ($payout->status === DriverPayoutRequest::STATUS_PENDING) {
                    $newBalance = round((float) $wallet->balance - $amount, 2);
                    if ($newBalance < -0.00001) {
                        throw ApiException::make('insufficient_balance', 'Wallet balance too low to pay out.', 422);
                    }
                    $wallet->forceFill([
                        'balance' => max(0, $newBalance),
                        'pending_payout' => max(0, round((float) $wallet->pending_payout - $amount, 2)),
                    ])->save();

                    DriverWalletTransaction::query()->create([
                        'user_id' => $payout->user_id,
                        'type' => 'debit',
                        'category' => 'payout',
                        'amount' => $amount,
                        'balance_after' => $wallet->balance,
                        'reference' => $payout->id,
                        'note' => 'Payout '.$payout->id,
                    ]);
                }
                $status = DriverPayoutRequest::STATUS_PAID;
            }

            $payout->forceFill([
                'status' => $status,
                'admin_note' => $data['admin_note'] ?? $payout->admin_note,
                'processed_at' => now('UTC'),
            ])->save();

            return ['payout' => $this->presentPayout($payout->fresh())];
        });
    }

    /**
     * @return array{payouts: list<array>}
     */
    public function adminPayouts(?string $status = null): array
    {
        $query = DriverPayoutRequest::query()->with('user')->orderByDesc('created_at');
        if ($status) {
            $query->where('status', $status);
        }

        return [
            'payouts' => $query->limit(100)->get()->map(function (DriverPayoutRequest $p) {
                $row = $this->presentPayout($p);
                $row['driver'] = [
                    'public_id' => $p->user?->public_id,
                    'name' => $p->user?->name,
                    'phone' => $p->user?->phone,
                ];

                return $row;
            })->values()->all(),
        ];
    }

    /** Adds money to a customer balance inside the caller's transaction. */
    public function creditCustomer(User $user, float $amount, string $category, string $note): array
    {
        $this->ensureWallet($user);
        $wallet = DriverWallet::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
        $this->creditLocked($wallet, round($amount, 2), $category, null, $note);

        return $this->presentWallet($wallet->fresh());
    }

    private function creditLocked(DriverWallet $wallet, float $amount, string $category, ?string $orderId, string $note): void
    {
        $newBalance = round((float) $wallet->balance + $amount, 2);
        $wallet->forceFill(['balance' => $newBalance])->save();

        DriverWalletTransaction::query()->create([
            'user_id' => $wallet->user_id,
            'type' => 'credit',
            'category' => $category,
            'amount' => $amount,
            'balance_after' => $newBalance,
            'order_id' => $orderId,
            'note' => $note,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentWallet(DriverWallet $wallet): array
    {
        $available = round((float) $wallet->balance - (float) $wallet->pending_payout, 2);

        return [
            'balance' => number_format((float) $wallet->balance, 2, '.', ''),
            'pending_payout' => number_format((float) $wallet->pending_payout, 2, '.', ''),
            'available' => number_format(max(0, $available), 2, '.', ''),
            'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTransaction(DriverWalletTransaction $t): array
    {
        return [
            'id' => $t->id,
            'type' => $t->type,
            'category' => $t->category,
            'amount' => number_format((float) $t->amount, 2, '.', ''),
            'balance_after' => number_format((float) $t->balance_after, 2, '.', ''),
            'order_id' => $t->order_id,
            'reference' => $t->reference,
            'note' => $t->note,
            'created_at' => $t->created_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPayout(DriverPayoutRequest $p): array
    {
        return [
            'id' => $p->id,
            'amount' => number_format((float) $p->amount, 2, '.', ''),
            'status' => $p->status,
            'method' => $p->method,
            'admin_note' => $p->admin_note,
            'processed_at' => $p->processed_at?->utc()->toIso8601String(),
            'created_at' => $p->created_at?->utc()->toIso8601String(),
        ];
    }

    private function uniquePayoutId(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $id = 'RPO-'.$suffix;
        } while (DriverPayoutRequest::query()->where('id', $id)->exists());

        return $id;
    }
}
