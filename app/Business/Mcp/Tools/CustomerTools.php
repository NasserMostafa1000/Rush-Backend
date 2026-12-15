<?php

namespace App\Business\Mcp\Tools;

use App\Business\Services\CatalogService;
use App\Business\Services\DriverWalletService;
use App\Business\Services\OrderService;
use App\Business\Services\SavedAddressService;
use App\Data\Models\User;

/**
 * Tools for a signed-in Rush app customer (personal or store). Every tool only
 * sees the caller's own data. Names start with my_ / rush_ so the agent can
 * tell them apart from the dashboard tools.
 */
final class CustomerTools extends ToolGroup
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SavedAddressService $addresses,
        private readonly CatalogService $catalog,
        private readonly DriverWalletService $wallets,
    ) {}

    /** @return list<string> */
    public static function names(): array
    {
        return array_merge(
            ['my_profile', 'my_orders', 'my_order', 'track_my_order', 'cancel_my_order', 'my_saved_addresses', 'my_balance', 'rush_prices'],
            CustomerServiceTools::names(),
        );
    }

    public function tools(): array
    {
        return [
            self::tool(
                'my_profile',
                'App customer only: the signed-in customer\'s name, phone, account type (personal or store), language and loyalty points.',
                [], [], true,
                fn (array $args, User $user): array => [
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'account_type' => (int) $user->user_role_id === 2 ? 'store' : 'personal',
                    'language' => $user->preferred_language,
                    'loyalty_points' => (int) ($user->loyalty_points ?? 0),
                ],
            ),
            self::tool(
                'my_orders',
                'App customer only: the customer\'s own orders, newest first, with status, total and payment method.',
                ['limit' => self::int('How many orders (default 10)')],
                [], true,
                fn (array $args, User $user): array => $this->myOrders($user, self::limit($args, 10)),
            ),
            self::tool(
                'my_order',
                'App customer only: full details of one of the customer\'s orders (stops, driver, prices, payment, timeline).',
                ['order_id' => self::str('The order id, e.g. RSH-ABC123')],
                ['order_id'], true,
                fn (array $args, User $user): array => $this->orders->show($user, strtoupper(trim((string) $args['order_id']))),
            ),
            self::tool(
                'track_my_order',
                'App customer only: live tracking of one of the customer\'s orders: status, driver and where the driver is now.',
                ['order_id' => self::str('The order id')],
                ['order_id'], true,
                fn (array $args, User $user): array => $this->orders->tracking($user, strtoupper(trim((string) $args['order_id']))),
            ),
            self::tool(
                'cancel_my_order',
                'App customer only: cancels one of the customer\'s orders that is not picked up yet. A card payment is refunded to the card. Needs a reason.',
                ['order_id' => self::str('The order id'), 'reason' => self::str('Why the customer cancels')],
                ['order_id', 'reason'], false,
                fn (array $args, User $user): array => $this->orders->cancel($user, strtoupper(trim((string) $args['order_id'])), (string) $args['reason']),
                destructive: true,
            ),
            self::tool(
                'my_saved_addresses',
                'App customer only: the customer\'s saved addresses (home, work, other) with building and flat/office.',
                [], [], true,
                fn (array $args, User $user): array => $this->addresses->listFor($user),
            ),
            self::tool(
                'my_balance',
                'App customer only: the customer\'s balance (goods value drivers collected for them) and recent movements.',
                [], [], true,
                fn (array $args, User $user): array => $this->wallets->dashboard($user),
            ),
            self::tool(
                'rush_prices',
                'App customer only: how Rush prices a delivery: services, price per km, minimum order fee, app commission and vehicles. Amounts in AED.',
                [], [], true,
                fn (array $args, User $user): array => [
                    'services' => $this->catalog->services(),
                    'vehicles' => $this->catalog->transportations(),
                    'min_order_fee' => \App\Business\Support\TripRules::minOrderFee(),
                    'app_commission' => \App\Business\Support\TripRules::appCommission(),
                ],
            ),
        ];
    }

    private function myOrders(User $user, int $limit): array
    {
        $list = $this->orders->index($user, ['per_page' => $limit]);
        $items = $list['orders'] ?? $list['data'] ?? $list;

        return ['orders' => array_slice(is_array($items) ? $items : [], 0, $limit)];
    }
}
