<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\SavedCard;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Customer cards saved with Stripe SetupIntents. Rush keeps only the Stripe
 * PaymentMethod id plus brand / last 4 / expiry for display.
 */
class SavedCardService
{
    public const MAX_CARDS = 10;

    public function __construct(private readonly StripePaymentGateway $stripe) {}

    public function list(User $user): array
    {
        return [
            'cards' => SavedCard::query()
                ->where('user_id', $user->id)
                ->orderByDesc('is_default')
                ->orderByDesc('id')
                ->get()
                ->map(fn (SavedCard $c) => $this->present($c))
                ->values()
                ->all(),
        ];
    }

    /** The user's Stripe Customer, created once and stored on the user. */
    public function ensureCustomer(User $user): string
    {
        if ($user->stripe_customer_id) {
            return $user->stripe_customer_id;
        }

        return DB::transaction(function () use ($user) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->stripe_customer_id) {
                return $user->stripe_customer_id = $locked->stripe_customer_id;
            }
            $id = $this->stripe->createCustomer(
                (string) ($locked->public_id ?? $locked->id),
                $locked->name,
                $locked->phone ? '+'.ltrim((string) $locked->phone, '+') : null,
                $locked->email,
            );
            $locked->forceFill(['stripe_customer_id' => $id])->save();

            return $user->stripe_customer_id = $id;
        });
    }

    /** Step 1 of adding a card: the app shows Stripe's card sheet with this. */
    public function createSetupIntent(User $user): array
    {
        if (SavedCard::query()->where('user_id', $user->id)->count() >= self::MAX_CARDS) {
            throw ApiException::make('cards_limit', 'You can save up to '.self::MAX_CARDS.' cards.', 422);
        }
        $customer = $this->ensureCustomer($user);
        $intent = $this->stripe->createSetupIntent($customer, (string) $user->id);

        return [
            'setup_intent_id' => $intent['id'],
            'client_secret' => $intent['client_secret'],
            'customer_id' => $customer,
            'publishable_key' => config('services.stripe.key'),
        ];
    }

    /** Step 2: after the sheet succeeded, store the card it attached. */
    public function confirmSetupIntent(User $user, string $setupIntentId): array
    {
        $customer = $this->ensureCustomer($user);
        $intent = $this->stripe->retrieveSetupIntent($setupIntentId);

        if ($intent['customer'] !== $customer) {
            throw ApiException::make('setup_intent_forbidden', 'This card setup does not belong to you.', 403);
        }
        if ($intent['status'] !== 'succeeded' || ! $intent['payment_method']) {
            throw ApiException::make('setup_not_completed', 'The card was not confirmed by the bank yet.', 422);
        }

        $card = $this->storeFromStripe($user, $intent['payment_method'], $customer);

        return ['card' => $this->present($card)] + $this->list($user);
    }

    public function setDefault(User $user, string $publicId): array
    {
        $card = $this->owned($user, $publicId);
        DB::transaction(function () use ($user, $card) {
            SavedCard::query()->where('user_id', $user->id)->lockForUpdate()->get();
            SavedCard::query()->where('user_id', $user->id)->update(['is_default' => false]);
            $card->forceFill(['is_default' => true])->save();
        });
        $this->stripe->setDefaultPaymentMethod($this->ensureCustomer($user), $card->stripe_payment_method_id);

        return $this->list($user);
    }

    public function delete(User $user, string $publicId): array
    {
        $card = $this->owned($user, $publicId);
        $this->stripe->detachPaymentMethod($card->stripe_payment_method_id);
        $this->forget($card);

        return $this->list($user);
    }

    /**
     * The card to charge for an order: must be this user's, and on Stripe it
     * must still be attached to this user's Customer.
     */
    public function forCharge(User $user, string $publicId): SavedCard
    {
        $card = $this->owned($user, $publicId);
        $customer = $this->ensureCustomer($user);
        $pm = $this->stripe->retrievePaymentMethod($card->stripe_payment_method_id, $customer);
        if ($pm['customer'] !== $customer) {
            $this->forget($card);
            throw ApiException::make('card_unavailable', 'This card is no longer available. Please add it again.', 422);
        }
        if ($this->expired($pm['exp_month'], $pm['exp_year'])) {
            throw ApiException::make('card_expired', 'This card has expired.', 422);
        }

        return $card;
    }

    // -- Webhooks ----------------------------------------------------------

    public function onSetupIntentSucceeded(object $intent): void
    {
        $customer = is_string($intent->customer ?? null) ? $intent->customer : null;
        $pm = is_string($intent->payment_method ?? null) ? $intent->payment_method : null;
        $user = $customer ? User::query()->where('stripe_customer_id', $customer)->first() : null;
        if ($user && $pm) {
            $this->storeFromStripe($user, $pm, $customer);
        }
    }

    public function onPaymentMethodUpdated(object $pm): void
    {
        $data = StripePaymentGateway::cardFrom($pm);
        SavedCard::query()->where('stripe_payment_method_id', $data['id'])->update([
            'brand' => $data['brand'],
            'last4' => $data['last4'],
            'exp_month' => $data['exp_month'],
            'exp_year' => $data['exp_year'],
        ]);
    }

    public function onPaymentMethodDetached(object $pm): void
    {
        $card = SavedCard::query()->where('stripe_payment_method_id', (string) $pm->id)->first();
        if ($card) {
            $this->forget($card);
        }
    }

    // -- Helpers -----------------------------------------------------------

    private function storeFromStripe(User $user, string $paymentMethodId, string $customer): SavedCard
    {
        $pm = $this->stripe->retrievePaymentMethod($paymentMethodId, $customer);
        if ($pm['customer'] !== $customer) {
            throw ApiException::make('setup_intent_forbidden', 'This card does not belong to you.', 403);
        }

        return DB::transaction(function () use ($user, $pm) {
            $hasDefault = SavedCard::query()->where('user_id', $user->id)->lockForUpdate()->where('is_default', true)->exists();
            $card = SavedCard::query()->firstOrNew(['stripe_payment_method_id' => $pm['id']]);
            if ($card->exists && (int) $card->user_id !== (int) $user->id) {
                throw ApiException::make('setup_intent_forbidden', 'This card does not belong to you.', 403);
            }
            $card->fill([
                'public_id' => $card->public_id ?: (string) Str::ulid(),
                'user_id' => $user->id,
                'brand' => $pm['brand'],
                'last4' => $pm['last4'],
                'exp_month' => $pm['exp_month'],
                'exp_year' => $pm['exp_year'],
                'funding' => $pm['funding'],
            ]);
            if (! $card->exists) {
                $card->is_default = ! $hasDefault;
            }
            $card->save();

            return $card;
        });
    }

    private function forget(SavedCard $card): void
    {
        DB::transaction(function () use ($card) {
            $wasDefault = $card->is_default;
            $card->delete();
            if ($wasDefault) {
                SavedCard::query()->where('user_id', $card->user_id)->orderByDesc('id')->first()
                    ?->forceFill(['is_default' => true])->save();
            }
        });
    }

    private function owned(User $user, string $publicId): SavedCard
    {
        $card = SavedCard::query()->where('user_id', $user->id)->where('public_id', $publicId)->first();
        if (! $card) {
            throw ApiException::make('card_not_found', 'Card not found.', 404);
        }

        return $card;
    }

    private function expired(int $month, int $year): bool
    {
        return $year > 0 && ($year < (int) date('Y') || ($year === (int) date('Y') && $month < (int) date('n')));
    }

    public function present(SavedCard $c): array
    {
        return [
            'id' => $c->public_id,
            'brand' => $c->brand,
            'last4' => $c->last4,
            'exp_month' => $c->exp_month,
            'exp_year' => $c->exp_year,
            'expiry' => sprintf('%02d/%02d', $c->exp_month, $c->exp_year % 100),
            'funding' => $c->funding,
            'is_default' => $c->is_default,
            'expired' => $this->expired($c->exp_month, $c->exp_year),
        ];
    }
}
