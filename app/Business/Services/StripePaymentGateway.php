<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;

class StripePaymentGateway
{
    public function createPaymentIntent(int $amountMinor, string $currency, array $metadata = []): array
    {
        if (config('services.stripe.fake')) {
            $id = 'pi_fake_'.bin2hex(random_bytes(8));

            return [
                'id' => $id,
                'client_secret' => $id.'_secret_fake',
                'status' => 'requires_payment_method',
            ];
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            throw ApiException::make('stripe_not_configured', 'Stripe is not configured.', 500);
        }

        $stripe = new StripeClient($secret);
        $intent = $stripe->paymentIntents->create([
            'amount' => $amountMinor,
            'currency' => strtolower($currency),
            // No methods that leave the app for a third-party site: the customer
            // always finishes inside the payment sheet (card 3-D Secure/OTP included).
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            'metadata' => $metadata,
        ]);

        return [
            'id' => $intent->id,
            'client_secret' => $intent->client_secret,
            'status' => $intent->status,
        ];
    }

    /**
     * Refund a captured PaymentIntent back to the original payment method.
     *
     * @return array{id: string, status: string}
     */
    public function createRefund(string $paymentIntentId, int $amountMinor, ?string $reason = null): array
    {
        if (config('services.stripe.fake')) {
            return [
                'id' => 're_fake_'.bin2hex(random_bytes(8)),
                'status' => 'succeeded',
            ];
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            throw ApiException::make('stripe_not_configured', 'Stripe is not configured.', 500);
        }

        $stripe = new StripeClient($secret);
        $params = ['payment_intent' => $paymentIntentId];
        if ($amountMinor > 0) {
            $params['amount'] = $amountMinor;
        }
        // Stripe only accepts: duplicate | fraudulent | requested_by_customer
        if ($reason) {
            $params['reason'] = 'requested_by_customer';
        }

        $refund = $stripe->refunds->create($params);

        return [
            'id' => $refund->id,
            'status' => $refund->status ?? 'succeeded',
        ];
    }

    public function cancelPaymentIntent(string $paymentIntentId): void
    {
        if (config('services.stripe.fake')) {
            return;
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            return;
        }

        try {
            (new StripeClient($secret))->paymentIntents->cancel($paymentIntentId, []);
        } catch (\Throwable) {
            // Already captured/cancelled — refund path handles captured payments.
        }
    }

    public function constructEvent(string $payload, ?string $signatureHeader): object
    {
        if (config('services.stripe.fake')) {
            $data = json_decode($payload, false);
            if (! is_object($data)) {
                throw ApiException::make('webhook_invalid', 'Invalid Stripe webhook payload.', 400);
            }

            return $data;
        }

        $secret = config('services.stripe.webhook_secret');
        if (! $secret) {
            throw ApiException::make('stripe_not_configured', 'Stripe webhook secret is not configured.', 500);
        }

        try {
            return Webhook::constructEvent($payload, (string) $signatureHeader, $secret);
        } catch (UnexpectedValueException|SignatureVerificationException $e) {
            throw ApiException::make('webhook_invalid', 'Invalid Stripe webhook signature.', 400);
        }
    }
    // ---------------------------------------------------------------------
    // Saved cards (Customer + SetupIntent + PaymentMethod)
    // ---------------------------------------------------------------------

    private function client(): StripeClient
    {
        $secret = config('services.stripe.secret');
        if (! $secret) {
            throw ApiException::make('stripe_not_configured', 'Stripe is not configured.', 500);
        }

        return new StripeClient($secret);
    }

    private function fake(): bool
    {
        return (bool) config('services.stripe.fake');
    }

    public function createCustomer(string $userRef, ?string $name, ?string $phone, ?string $email): string
    {
        if ($this->fake()) {
            return 'cus_fake_'.bin2hex(random_bytes(6));
        }

        return $this->client()->customers->create(array_filter([
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'metadata' => ['user_id' => $userRef],
        ]), ['idempotency_key' => 'rush-customer-'.$userRef])->id;
    }

    /** @return array{id: string, client_secret: string} */
    public function createSetupIntent(string $customerId, string $userRef): array
    {
        if ($this->fake()) {
            $id = 'seti_fake_'.$customerId.'_'.bin2hex(random_bytes(4));

            return ['id' => $id, 'client_secret' => $id.'_secret_fake'];
        }

        $intent = $this->client()->setupIntents->create([
            'customer' => $customerId,
            // Customer agreed in the app that this card may be charged later.
            'usage' => 'off_session',
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            'metadata' => ['user_id' => $userRef],
        ]);

        return ['id' => $intent->id, 'client_secret' => $intent->client_secret];
    }

    /** @return array{status: string, customer: ?string, payment_method: ?string} */
    public function retrieveSetupIntent(string $setupIntentId): array
    {
        if ($this->fake()) {
            if (! preg_match('/^seti_fake_(cus_fake_[a-f0-9]+)_/', $setupIntentId, $m)) {
                throw ApiException::make('setup_intent_invalid', 'Unknown setup intent.', 422);
            }

            return ['status' => 'succeeded', 'customer' => $m[1], 'payment_method' => 'pm_fake_'.substr(md5($setupIntentId), 0, 12)];
        }

        $intent = $this->client()->setupIntents->retrieve($setupIntentId);

        return [
            'status' => (string) $intent->status,
            'customer' => is_string($intent->customer) ? $intent->customer : ($intent->customer->id ?? null),
            'payment_method' => is_string($intent->payment_method) ? $intent->payment_method : ($intent->payment_method->id ?? null),
        ];
    }

    /** @return array{id: string, customer: ?string, brand: string, last4: string, exp_month: int, exp_year: int, funding: ?string} */
    public function retrievePaymentMethod(string $paymentMethodId, ?string $fakeCustomer = null): array
    {
        if ($this->fake()) {
            return [
                'id' => $paymentMethodId, 'customer' => $fakeCustomer, 'brand' => 'visa', 'last4' => '4242',
                'exp_month' => 12, 'exp_year' => (int) date('Y') + 3, 'funding' => 'credit',
            ];
        }

        $pm = $this->client()->paymentMethods->retrieve($paymentMethodId);

        return self::cardFrom($pm);
    }

    /** Card fields from a Stripe PaymentMethod object (API or webhook). */
    public static function cardFrom(object $pm): array
    {
        $card = $pm->card ?? null;

        return [
            'id' => (string) $pm->id,
            'customer' => is_string($pm->customer ?? null) ? $pm->customer : ($pm->customer->id ?? null),
            'brand' => (string) ($card->brand ?? 'card'),
            'last4' => (string) ($card->last4 ?? '0000'),
            'exp_month' => (int) ($card->exp_month ?? 0),
            'exp_year' => (int) ($card->exp_year ?? 0),
            'funding' => $card->funding ?? null,
        ];
    }

    public function detachPaymentMethod(string $paymentMethodId): void
    {
        if ($this->fake()) {
            return;
        }

        try {
            $this->client()->paymentMethods->detach($paymentMethodId);
        } catch (\Stripe\Exception\InvalidRequestException) {
            // Already detached on Stripe: the local row is removed anyway.
        }
    }

    public function setDefaultPaymentMethod(string $customerId, string $paymentMethodId): void
    {
        if ($this->fake()) {
            return;
        }

        $this->client()->customers->update($customerId, [
            'invoice_settings' => ['default_payment_method' => $paymentMethodId],
        ]);
    }

    /**
     * Charge a saved card while the customer is in the app (on-session).
     * A decline does not throw: the intent is returned with its status and
     * the bank's message, so the app can retry with another card.
     *
     * @return array{id: string, client_secret: string, status: string, error: ?string}
     */
    public function chargeSavedCard(
        int $amountMinor,
        string $currency,
        string $customerId,
        string $paymentMethodId,
        array $metadata,
        string $idempotencyKey,
    ): array {
        if ($this->fake()) {
            $id = 'pi_fake_'.bin2hex(random_bytes(8));

            return ['id' => $id, 'client_secret' => $id.'_secret_fake', 'status' => 'processing', 'error' => null];
        }

        try {
            $intent = $this->client()->paymentIntents->create([
                'amount' => $amountMinor,
                'currency' => strtolower($currency),
                'customer' => $customerId,
                'payment_method' => $paymentMethodId,
                'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
                'confirm' => true,
                'metadata' => $metadata,
            ], ['idempotency_key' => $idempotencyKey]);

            return ['id' => $intent->id, 'client_secret' => $intent->client_secret, 'status' => $intent->status, 'error' => null];
        } catch (\Stripe\Exception\CardException $e) {
            $intent = $e->getError()->payment_intent ?? null;
            if (! $intent) {
                throw ApiException::make('card_declined', $e->getMessage(), 402);
            }

            return [
                'id' => $intent->id,
                'client_secret' => $intent->client_secret,
                'status' => (string) $intent->status,
                'error' => $e->getError()->message ?? $e->getMessage(),
            ];
        }
    }
}
