<?php

namespace App\Business\Mcp\Tools;

use App\Business\Services\DriverWalletService;
use App\Business\Services\LegalContentService;
use App\Business\Services\LoyaltyPointsService;
use App\Business\Services\LoyaltyService;
use App\Business\Services\NotificationService;
use App\Business\Services\OrderService;
use App\Business\Services\ReceiptService;
use App\Business\Services\RoadDistanceService;
use App\Business\Services\SavedAddressService;
use App\Business\Services\SupportTicketService;
use App\Business\Support\TripRules;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;

/**
 * More app-customer tools: price quotes, addresses, ratings, drop-off change,
 * receipts, notifications, support tickets, loyalty, payouts, legal and a
 * guide to the app. Each tool only touches the caller's own data.
 */
final class CustomerServiceTools extends ToolGroup
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SavedAddressService $addresses,
        private readonly ReceiptService $receipts,
        private readonly NotificationService $notifications,
        private readonly SupportTicketService $tickets,
        private readonly LoyaltyService $loyalty,
        private readonly LoyaltyPointsService $points,
        private readonly DriverWalletService $wallets,
        private readonly LegalContentService $legal,
        private readonly RoadDistanceService $roads,
    ) {}

    /** @return list<string> */
    public static function names(): array
    {
        return [
            'quote_delivery_price', 'add_saved_address', 'delete_saved_address', 'rate_my_order',
            'change_my_order_dropoff', 'my_order_receipt', 'my_notifications', 'mark_my_notifications_read',
            'my_support_tickets', 'open_support_ticket', 'my_loyalty', 'request_balance_payout',
            'rush_terms', 'rush_privacy', 'rush_app_guide',
        ];
    }

    public function tools(): array
    {
        $num = fn (string $d) => ['type' => 'number', 'description' => $d];
        $place = [
            'latitude' => $num('Latitude'),
            'longitude' => $num('Longitude'),
            'address' => self::str('Address text'),
            'building_name' => self::str('Building name (optional)'),
            'apartment_number' => self::str('Flat or office number (optional)'),
        ];

        return [
            self::tool(
                'quote_delivery_price',
                'App customer only: estimates a Send/Receive delivery price in AED between two points: road distance, price per km, minimum order fee, vehicle surcharge, app commission and total.',
                [
                    'pickup_latitude' => $num('Pickup latitude'), 'pickup_longitude' => $num('Pickup longitude'),
                    'dropoff_latitude' => $num('Drop-off latitude'), 'dropoff_longitude' => $num('Drop-off longitude'),
                    'speed' => self::str('standard or rush (Rush In Minutes)', ['standard', 'rush']),
                    'vehicle' => self::str('Vehicle code, e.g. motorcycle, car, van (default motorcycle)'),
                ],
                ['pickup_latitude', 'pickup_longitude', 'dropoff_latitude', 'dropoff_longitude'], true,
                fn (array $a, User $u): array => $this->quote($a),
            ),
            self::tool(
                'add_saved_address',
                'App customer only: saves a new address for the customer (home, work or other).',
                ['label' => self::str('home, work or other', ['home', 'work', 'other'])] + $place,
                ['label', 'latitude', 'longitude', 'address'], false,
                fn (array $a, User $u): array => $this->addresses->create($u, $a),
            ),
            self::tool(
                'delete_saved_address',
                'App customer only: deletes one of the customer\'s saved addresses by its id (from my_saved_addresses).',
                ['address_id' => self::int('The address id', 1, PHP_INT_MAX)],
                ['address_id'], false,
                fn (array $a, User $u): array => $this->addresses->delete($u, (int) $a['address_id']),
                destructive: true,
            ),
            self::tool(
                'rate_my_order',
                'App customer only: rates a delivered order and its driver, 1 to 5 stars, with an optional comment.',
                ['order_id' => self::str('The order id'), 'rating' => self::int('Stars 1-5', 1, 5), 'comment' => self::str('Optional comment')],
                ['order_id', 'rating'], false,
                fn (array $a, User $u): array => $this->orders->rate($u, self::id($a), (int) $a['rating'], $a['comment'] ?? null),
            ),
            self::tool(
                'change_my_order_dropoff',
                'App customer only: changes the drop-off place of one of the customer\'s orders before it is delivered. The price may change with the distance.',
                ['order_id' => self::str('The order id')] + array_combine(
                    array_map(fn ($k) => 'dropoff_'.$k, array_keys($place)),
                    array_values($place),
                ) + ['dropoff_notes' => self::str('Notes for the driver (optional)')],
                ['order_id', 'dropoff_latitude', 'dropoff_longitude'], false,
                fn (array $a, User $u): array => $this->orders->changeDropoff($u, self::id($a), array_diff_key($a, ['order_id' => 1])),
            ),
            self::tool(
                'my_order_receipt',
                'App customer only: a link to the printable receipt of one of the customer\'s orders (valid 7 days).',
                ['order_id' => self::str('The order id')],
                ['order_id'], true,
                fn (array $a, User $u): array => $this->receipts->forUser($u, self::id($a)),
            ),
            self::tool(
                'my_notifications',
                'App customer only: the customer\'s latest notifications.',
                ['limit' => self::int('How many (default 20)')],
                [], true,
                fn (array $a, User $u): array => $this->notifications->listFor($u, self::limit($a)),
            ),
            self::tool(
                'mark_my_notifications_read',
                'App customer only: marks all the customer\'s notifications as read.',
                [], [], false,
                fn (array $a, User $u): array => $this->notifications->markAllRead($u),
            ),
            self::tool(
                'my_support_tickets',
                'App customer only: the customer\'s support tickets and their status.',
                ['status' => self::str('Only this status', ['open', 'in_progress', 'resolved', 'closed'])],
                [], true,
                fn (array $a, User $u): array => $this->tickets->indexForUser($u, $a['status'] ?? null),
            ),
            self::tool(
                'open_support_ticket',
                'App customer only: opens a support ticket for the Rush team, optionally about one order.',
                [
                    'issue_type' => self::str('One of: delay, damaged, payment, account, other'),
                    'subject' => self::str('Short subject'),
                    'description' => self::str('What happened, in the customer\'s words'),
                    'order_id' => self::str('Related order id (optional)'),
                ],
                ['issue_type', 'subject', 'description'], false,
                fn (array $a, User $u): array => $this->tickets->create($u, $a),
            ),
            self::tool(
                'my_loyalty',
                'App customer only: how Rush loyalty points work, the customer\'s points, invite code and points history.',
                [], [], true,
                fn (array $a, User $u): array => [
                    'rules' => $this->loyalty->info(),
                    'points' => (int) ($u->loyalty_points ?? 0),
                    'invite_code' => $u->invite_code,
                    'history' => $this->points->history($u, 20),
                ],
            ),
            self::tool(
                'request_balance_payout',
                'App customer only: asks Rush to pay out the customer\'s balance (goods value collected by drivers).',
                ['amount' => $num('Amount in AED'), 'method' => self::str('bank_transfer or cash (optional)')],
                ['amount'], false,
                fn (array $a, User $u): array => $this->wallets->requestPayout($u, (float) $a['amount'], $a['method'] ?? null),
            ),
            self::tool(
                'rush_terms',
                'Rush customer Terms & Conditions (English and Arabic).',
                [], [], true,
                fn (array $a, User $u): array => $this->legal->get('customer', 'terms'),
            ),
            self::tool(
                'rush_privacy',
                'Rush customer Privacy Policy (English and Arabic).',
                [], [], true,
                fn (array $a, User $u): array => $this->legal->get('customer', 'privacy'),
            ),
            self::tool(
                'rush_app_guide',
                'How to use the Rush customer app: every screen and how to send, receive, shop, pay, track, cancel and get help. Use it to guide the customer step by step.',
                [], [], true,
                fn (array $a, User $u): string => (string) file_get_contents(resource_path('agent/customer-app-guide.md')),
            ),
        ];
    }

    private static function id(array $a): string
    {
        return strtoupper(trim((string) $a['order_id']));
    }

    private function quote(array $a): array
    {
        $route = $this->roads->route([
            [(float) $a['pickup_latitude'], (float) $a['pickup_longitude']],
            [(float) $a['dropoff_latitude'], (float) $a['dropoff_longitude']],
        ]);
        if ($route === null) {
            self::fail('The road distance is not available right now.');
        }
        $km = round($route['meters'] / 1000, 2);
        $rush = ($a['speed'] ?? 'standard') === 'rush';
        $service = Service::query()->find(Service::SEND_A_PACKAGE);
        $perKm = (float) ($service?->standard_price ?? 0);
        $rushFee = $rush ? TripRules::rushFee() : 0.0;
        $vehicle = ServiceTransportation::query()->where('code', strtolower((string) ($a['vehicle'] ?? 'motorcycle')))->first();

        $min = TripRules::minOrderFee();
        $distanceFee = TripRules::distanceFee($km, $perKm);
        $vehicleFee = round((float) ($vehicle?->surcharge_price ?? 0), 2);
        $commission = TripRules::appCommission();

        return [
            'distance_km' => $km,
            'speed' => $rush ? 'rush' : 'standard',
            'vehicle' => $vehicle?->code ?? 'motorcycle',
            'price_per_km' => round($perKm, 2),
            'min_order_fee' => $min,
            'distance_fee' => $distanceFee,
            'vehicle_surcharge' => $vehicleFee,
            'rush_fee' => $rushFee,
            'app_commission' => $commission,
            'total_aed' => round($min + $distanceFee + $vehicleFee + $commission + $rushFee, 2),
            'note' => 'Estimate. The final price is shown in the app before the customer confirms.',
        ];
    }
}
