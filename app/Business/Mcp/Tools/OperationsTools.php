<?php

namespace App\Business\Mcp\Tools;

use App\Business\Services\DriverWalletService;
use App\Business\Services\NotificationService;
use App\Business\Services\PromoCodeService;
use App\Business\Services\SupportTicketService;
use App\Data\Models\DriverPayoutRequest;
use App\Data\Models\Order;
use App\Data\Models\PromoCode;
use App\Data\Models\SupportTicket;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Carbon\Carbon;

/** Customers, support tickets, driver payouts, promo codes and push notifications. */
final class OperationsTools extends ToolGroup
{
    public function __construct(
        private readonly SupportTicketService $tickets,
        private readonly DriverWalletService $wallets,
        private readonly PromoCodeService $promos,
        private readonly NotificationService $notifications,
    ) {}

    public function tools(): array
    {
        $audiences = ['all', 'customers', 'stores', 'drivers', 'customers_and_stores'];

        return [
            self::tool('list_customers', 'Finds Rush customers (personal) and store accounts, with their order count and loyalty points.',
                ['search' => self::str('Name, phone or email'), 'type' => self::str('Account type', ['personal', 'store']), 'limit' => self::int('How many (default 20)')],
                [], true, fn (array $a, User $u): array => $this->customers($a)),
            self::tool('list_support_tickets', 'Lists support tickets from customers and drivers, newest first.',
                ['status' => self::str('Only this status', SupportTicket::STATUSES), 'limit' => self::int('How many (default 20)')],
                [], true, fn (array $a, User $u): array => ['tickets' => array_slice($this->tickets->indexForAdmin($a['status'] ?? null)['tickets'], 0, self::limit($a))]),
            self::tool('update_support_ticket', "Changes a ticket's status and/or writes the admin's reply note that the user sees.",
                ['ticket_id' => self::str('The ticket id'), 'status' => self::str('New status', SupportTicket::STATUSES), 'admin_note' => self::str('Reply shown to the user')],
                ['ticket_id'], false, fn (array $a, User $u): array => $this->tickets->updateByAdmin((string) $a['ticket_id'], array_intersect_key($a, array_flip(['status', 'admin_note'])))),
            self::tool('list_payout_requests', "Drivers' requests to withdraw their wallet balance.",
                ['status' => self::str('Only this status', DriverPayoutRequest::STATUSES), 'limit' => self::int('How many (default 20)')],
                [], true, fn (array $a, User $u): array => ['payouts' => array_slice($this->wallets->adminPayouts($a['status'] ?? null)['payouts'], 0, self::limit($a))]),
            self::tool('process_payout_request', 'Approves, rejects or marks as paid a driver payout request. Rejecting returns the amount to the wallet.',
                ['payout_id' => self::str('The payout request id'), 'status' => self::str('New status', ['approved', 'rejected', 'paid']), 'admin_note' => self::str('Note for the driver')],
                ['payout_id', 'status'], false, fn (array $a, User $u): array => $this->wallets->processPayout((string) $a['payout_id'], $a), destructive: true),
            self::tool('list_promo_codes', 'Lists promo codes with their discount, use count and whether they are active.',
                [], [], true, fn (array $a, User $u): array => $this->promos->list()),
            self::tool('create_promo_code', 'Creates a promo code. type "percent" (value 1-100) or "fixed" (value in AED). Dates are YYYY-MM-DD.',
                [
                    'code' => self::str('The code customers type, e.g. RUSH20'), 'type' => self::str('Discount type', ['percent', 'fixed']),
                    'value' => ['type' => 'number', 'description' => 'Percent or AED amount', 'minimum' => 0.01],
                    'max_redemptions' => self::int('How many times it can be used in total', 1, 1000000),
                    'starts_at' => self::str('First day, YYYY-MM-DD'), 'expires_at' => self::str('Last day, YYYY-MM-DD'),
                ],
                ['code', 'type', 'value'], false, fn (array $a, User $u): array => $this->createPromo($a)),
            self::tool('set_promo_code_active', 'Turns a promo code on or off.',
                ['code' => self::str('The promo code'), 'active' => self::bool('true to turn on, false to turn off')],
                ['code', 'active'], false, fn (array $a, User $u): array => $this->togglePromo((string) $a['code'], (bool) $a['active'])),
            self::tool('send_push_notification', 'Sends a push notification to a group of Rush users, in English and Arabic.',
                [
                    'audience' => self::str('Who receives it', $audiences),
                    'title_en' => self::str('Title in English'), 'title_ar' => self::str('Title in Arabic'),
                    'body_en' => self::str('Text in English'), 'body_ar' => self::str('Text in Arabic'),
                ],
                ['audience', 'title_en', 'title_ar', 'body_en', 'body_ar'], false,
                fn (array $a, User $u): array => $this->notifications->queueAdminBroadcast([
                    'audience' => in_array($a['audience'], $audiences, true) ? $a['audience'] : self::fail('Unknown audience.'),
                    'title_en' => (string) $a['title_en'], 'title_ar' => (string) $a['title_ar'],
                    'body_en' => (string) $a['body_en'], 'body_ar' => (string) $a['body_ar'], 'route' => null,
                ])),
        ];
    }

    private function customers(array $args): array
    {
        $role = ($args['type'] ?? null) === 'store' ? [UserRole::STORE] : (($args['type'] ?? null) === 'personal' ? [UserRole::PERSONAL] : [UserRole::PERSONAL, UserRole::STORE]);
        $query = User::query()->whereIn('user_role_id', $role)->latest('id');
        if (filled($term = trim((string) ($args['search'] ?? '')))) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%"));
        }
        $users = $query->limit(self::limit($args))->get();
        $counts = Order::query()->whereIn('user_id', $users->pluck('id'))->selectRaw('user_id, COUNT(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        return ['customers' => $users->map(fn (User $c): array => [
            'id' => $c->public_id, 'name' => $c->name, 'phone' => $c->phone, 'email' => $c->email,
            'type' => (int) $c->user_role_id === UserRole::STORE ? 'store' : 'personal',
            'orders' => (int) ($counts[$c->id] ?? 0), 'loyalty_points' => (int) $c->loyalty_points,
            'joined' => self::date($c->created_at),
        ])->all()];
    }

    private function createPromo(array $a): array
    {
        if ($a['type'] === 'percent' && (float) $a['value'] > 100) {
            self::fail('A percent discount can be at most 100.');
        }
        foreach (['starts_at' => 'startOfDay', 'expires_at' => 'endOfDay'] as $key => $edge) {
            if (filled($a[$key] ?? null)) {
                $a[$key] = Carbon::parse((string) $a[$key], 'Asia/Dubai')->{$edge}()->utc();
            }
        }

        return $this->promos->create($a);
    }

    private function togglePromo(string $code, bool $active): array
    {
        $promo = PromoCode::query()->where('code', strtoupper(trim($code)))->first() ?? self::fail("Promo code {$code} was not found.");
        $promo->forceFill(['is_active' => $active])->save();

        return ['code' => $promo->code, 'active' => $active];
    }
}
