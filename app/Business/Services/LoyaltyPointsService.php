<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\LoyaltyTransaction;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Points ledger: every balance change made by the platform goes through here.
 */
class LoyaltyPointsService
{
    public function __construct(
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Runs when an order is delivered: may complete an invite and reward the inviter. */
    public function onOrderDelivered(User $customer): void
    {
        $this->rewardInviter($customer);
    }

    /**
     * Turns points into AED in the customer balance at the admin rate
     * (loyalty.aed_per_point). Points come only from invite rewards.
     *
     * @return array{points: int, amount: float, balance: int, wallet: array}
     */
    public function redeemToWallet(User $user, ?int $requested = null): array
    {
        return DB::transaction(function () use ($user, $requested) {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $available = (int) $owner->loyalty_points;
            $points = $requested === null ? $available : min($requested, $available);
            if ($points <= 0) {
                throw ApiException::make('no_points', 'You have no points to redeem.', 422);
            }
            $amount = $this->loyalty->aedForPoints($points);
            if ($amount <= 0) {
                throw ApiException::make('points_too_few', 'Not enough points for any amount yet.', 422);
            }

            $balance = $available - $points;
            $owner->forceFill(['loyalty_points' => $balance])->saveQuietly();
            self::record($owner->id, LoyaltyTransaction::REDEEMED, -$points, $balance);
            $wallet = app(DriverWalletService::class)->creditCustomer(
                $owner,
                $amount,
                'loyalty_redeem',
                "Redeemed {$points} loyalty points",
            );
            $user->loyalty_points = $balance;

            return ['points' => $points, 'amount' => $amount, 'balance' => $balance, 'wallet' => $wallet];
        });
    }

    /** Deducts points used on an order. */
    public function spend(User $user, int $points, string $orderId): void
    {
        $this->change($user, -abs($points), LoyaltyTransaction::REDEEMED, $orderId);
    }

    /** Returns points used on a cancelled order. Safe to call more than once. */
    public function refundOrder(Order $order): void
    {
        $points = (int) $order->loyalty_points_redeemed;
        if ($points <= 0) {
            return;
        }

        DB::transaction(function () use ($order, $points) {
            $owner = User::query()->lockForUpdate()->find($order->user_id);
            $done = LoyaltyTransaction::query()
                ->where('order_id', $order->id)
                ->where('type', LoyaltyTransaction::REFUNDED)
                ->exists();
            if ($owner && ! $done) {
                $this->change($owner, $points, LoyaltyTransaction::REFUNDED, $order->id);
            }
        });
    }

    /**
     * @return array{summary: array, transactions: list<array>, pagination: array}
     */
    public function history(User $user, int $perPage = 20): array
    {
        $info = $this->loyalty->info();
        $page = LoyaltyTransaction::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(min(50, max(1, $perPage)));

        return [
            'summary' => [
                'balance' => (int) $user->fresh()->loyalty_points,
                'invites' => [
                    'current' => $this->pendingInvites($user->id)->count(),
                    'target' => $info['invites_per_reward'],
                    'reward_points' => $info['invite_reward_points'],
                    'orders_per_friend' => $info['min_completed_orders_for_invite'],
                    'joined' => User::query()->where('invited_by_user_id', $user->id)->count(),
                    'link' => $user->invite_code ? route('invite', ['code' => $user->invite_code]) : null,
                ],
            ],
            'transactions' => $page->getCollection()->map(fn (LoyaltyTransaction $t) => [
                'id' => $t->public_id,
                'type' => $t->type,
                'points' => $t->points,
                'balance_after' => $t->balance_after,
                'order_id' => $t->order_id,
                'created_at' => $t->created_at?->toIso8601String(),
            ])->values()->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ];
    }

    private function rewardInviter(User $invitee): void
    {
        $invitee = $invitee->fresh();
        if (! $invitee?->invited_by_user_id || $invitee->invite_reward_granted) {
            return;
        }

        $info = $this->loyalty->info();
        if (! $invitee->invite_qualified_at) {
            // Anti-abuse: an invite made from the inviter's own phone never counts.
            if ($this->sharesDevice($invitee->id, (int) $invitee->invited_by_user_id)) {
                return;
            }
            // Only real orders count: delivered, and not delivered by the inviter.
            $completed = Order::query()
                ->where('user_id', $invitee->id)
                ->where('status_id', OrderStatus::DELIVERED)
                ->where(fn ($q) => $q->whereNull('driver_id')->orWhere('driver_id', '!=', $invitee->invited_by_user_id))
                ->count();
            if ($completed < max(1, $info['min_completed_orders_for_invite'])) {
                return;
            }
            $invitee->forceFill(['invite_qualified_at' => now('UTC')])->saveQuietly();
        }

        $this->rewardInviteGroups(
            (int) $invitee->invited_by_user_id,
            $info['invites_per_reward'],
            $info['invite_reward_points'],
        );
    }

    /**
     * Pays $points for every $target completed invites. Each invite is used once, and the
     * row lock on the inviter keeps parallel deliveries from paying twice.
     */
    private function rewardInviteGroups(int $inviterId, int $target, int $points): void
    {
        $earned = DB::transaction(function () use ($inviterId, $target, $points) {
            $inviter = User::query()->lockForUpdate()->find($inviterId);
            if (! $inviter) {
                return 0;
            }

            // Reward switched off: these invites never count later.
            if ($points <= 0) {
                $this->pendingInvites($inviterId)->toBase()->update(['invite_reward_granted' => true]);

                return 0;
            }

            $earned = 0;
            while (count($ids = $this->pendingInvites($inviterId)->orderBy('id')->limit($target)->pluck('id')->all()) === $target) {
                User::query()->whereIn('id', $ids)->toBase()->update(['invite_reward_granted' => true]);
                $this->change($inviter, $points, LoyaltyTransaction::INVITE_REWARD);
                $earned += $points;
            }

            return $earned;
        });

        if ($earned > 0) {
            $this->notifyEarned(User::query()->findOrFail($inviterId), $earned);
        }
    }

    private function sharesDevice(int $a, int $b): bool
    {
        return \App\Data\Models\UserDeviceToken::query()->where('user_id', $a)
            ->whereIn('token', \App\Data\Models\UserDeviceToken::query()->where('user_id', $b)->select('token'))
            ->exists();
    }

    private function pendingInvites(int $inviterId): Builder
    {
        return User::query()
            ->where('invited_by_user_id', $inviterId)
            ->whereNotNull('invite_qualified_at')
            ->where('invite_reward_granted', false);
    }

    private function change(User $user, int $points, string $type, ?string $orderId = null): void
    {
        DB::transaction(function () use ($user, $points, $type, $orderId) {
            $current = (int) User::query()->lockForUpdate()->findOrFail($user->id)->loyalty_points;
            $balance = max(0, $current + $points);
            if ($balance === $current) {
                return;
            }

            // Quiet save: the User model logs only changes made outside this service.
            $user->forceFill(['loyalty_points' => $balance])->saveQuietly();
            self::record($user->id, $type, $balance - $current, $balance, $orderId);
        });
    }

    public static function record(int $userId, string $type, int $points, int $balance, ?string $orderId = null): void
    {
        LoyaltyTransaction::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $userId,
            'type' => $type,
            'points' => $points,
            'balance_after' => $balance,
            'order_id' => $orderId,
        ]);
    }

    private function notifyEarned(User $user, int $points): void
    {
        $this->notifications->push($user, [
            'title_en' => 'Loyalty points earned',
            'title_ar' => 'تم إضافة نقاط ولاء',
            'body_en' => "You earned {$points} loyalty points for inviting friends.",
            'body_ar' => "حصلت على {$points} نقطة ولاء مقابل دعوة أصدقائك.",
            'route' => '/loyalty',
            'data' => ['type' => LoyaltyTransaction::INVITE_REWARD, 'points' => $points],
        ]);
    }
}
