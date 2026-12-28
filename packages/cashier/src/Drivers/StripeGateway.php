<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Contracts\WebhookEventSource;
use AIArmada\Cashier\Drivers\Stripe\StripeCheckoutBuilder;
use AIArmada\Cashier\Drivers\Stripe\StripeCustomer;
use AIArmada\Cashier\Drivers\Stripe\StripeInvoice;
use AIArmada\Cashier\Drivers\Stripe\StripePayment;
use AIArmada\Cashier\Drivers\Stripe\StripePaymentMethod;
use AIArmada\Cashier\Drivers\Stripe\StripeSubscription;
use AIArmada\Cashier\Drivers\Stripe\StripeSubscriptionBuilder;
use AIArmada\Cashier\Exceptions\GatewayRetrievalException;
use AIArmada\Cashier\Exceptions\Payment\PaymentActionRequired;
use AIArmada\Cashier\Exceptions\Webhook\WebhookVerificationException;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\Cashier\Support\VerifiedWebhookHandler;
use AIArmada\Cashier\Support\WebhookHeaders;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Exceptions\IncompletePayment as LaravelIncompletePayment;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Laravel\Cashier\Invoice as CashierInvoice;
use Laravel\Cashier\Payment;
use Laravel\Cashier\PaymentMethod;
use Laravel\Cashier\Subscription;
use RuntimeException;
use SensitiveParameter;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

/**
 * Stripe payment gateway implementation.
 *
 * This gateway wraps Laravel Cashier for Stripe functionality,
 * providing a unified interface compatible with the multi-gateway system.
 */
class StripeGateway extends AbstractGateway implements WebhookEventSource
{
    public function name(): string
    {
        return 'stripe';
    }

    public function toSubscriptionContract(mixed $subscription): SubscriptionContract
    {
        if (! $subscription instanceof Subscription) {
            throw new InvalidArgumentException('Stripe subscriptions must wrap a Laravel Cashier subscription model.');
        }

        return new StripeSubscription($subscription);
    }

    public function client(): StripeClient
    {
        return Cashier::stripe();
    }

    public function customer(BillableContract $billable): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $stripeCustomer = $this->callBillableMethod($billable, 'asStripeCustomer');

        return new StripeCustomer($stripeCustomer, $billable);
    }

    /**
     * Create or get a customer on Stripe.
     *
     * @param  array<string, mixed>  $options
     */
    public function createCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $stripeCustomer = $this->callBillableMethod($billable, 'createOrGetStripeCustomer', [$options]);

        return new StripeCustomer($stripeCustomer, $billable);
    }

    /**
     * Update customer on Stripe.
     *
     * @param  array<string, mixed>  $options
     */
    public function updateCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $stripeCustomer = $this->callBillableMethod($billable, 'updateStripeCustomer', [$options]);

        return new StripeCustomer($stripeCustomer, $billable);
    }

    /**
     * Sync customer information to Stripe.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $stripeCustomer = $this->callBillableMethod($billable, 'syncStripeCustomerDetails', [$options]);

        return new StripeCustomer($stripeCustomer, $billable);
    }

    /**
     * Create a one-time charge.
     *
     * @param  array<string, mixed>  $options
     */
    public function charge(BillableContract $billable, int $amount, #[SensitiveParameter] ?string $paymentMethod = null, array $options = []): PaymentContract
    {
        ActionGuard::assertBillableInScope($billable);
        ActionGuard::optionalBoundedAmount($amount, 'charge amount');

        $idempotencyKey = $options['idempotency_key'] ?? null;
        $idempotencyKey = is_string($idempotencyKey) && mb_trim($idempotencyKey) !== ''
            ? mb_trim($idempotencyKey)
            : null;
        unset($options['idempotency_key']);

        $providerCustomerFrozen = ($options['provider_customer_frozen'] ?? false) === true;
        $providerCustomerId = $options['provider_customer_id'] ?? null;
        $providerCustomerId = is_string($providerCustomerId) && mb_trim($providerCustomerId) !== ''
            ? mb_trim($providerCustomerId)
            : null;
        unset(
            $options['provider_customer_id'],
            $options['provider_customer_frozen'],
            $options['client'],
            $options['client_frozen'],
        );

        if ($providerCustomerFrozen && $providerCustomerId !== null && $this->cashierOwnerModeEnabled()
            && ! $this->stripeCustomerBelongsToCurrentOwner($providerCustomerId)) {
            throw new AuthorizationException('Frozen Stripe customer is not accessible in the current owner scope.');
        }

        $canonicalCustomerId = $this->canonicalStripeCustomerId($billable);

        $chargeOptions = Arr::except($options, [
            'customer',
            'success_url',
            'failure_url',
            'cancel_url',
            'redirect_urls',
            'product_name',
            'reference',
        ]);

        $payment = PaymentOperationLimiter::run(
            $this->name(),
            'charge',
            $billable,
            function () use ($billable, $amount, $paymentMethod, $chargeOptions, $idempotencyKey, $providerCustomerFrozen, $providerCustomerId, $canonicalCustomerId): Payment {
                $params = array_merge([
                    'currency' => $billable->preferredCurrency(),
                ], $chargeOptions);
                $params['amount'] = $amount;

                if ($providerCustomerFrozen) {
                    unset($params['customer']);

                    if ($providerCustomerId !== null) {
                        $params['customer'] = $providerCustomerId;
                    }
                } elseif ($canonicalCustomerId !== null) {
                    $params['customer'] = $canonicalCustomerId;
                }

                if (! array_key_exists('customer', $params) || $params['customer'] === null || $params['customer'] === '') {
                    unset($params['customer']);
                }

                if ($paymentMethod !== null) {
                    $params = array_merge([
                        'confirmation_method' => 'automatic',
                        'confirm' => true,
                    ], $params);
                    $params['payment_method'] = $paymentMethod;

                    $requestOptions = $idempotencyKey !== null
                        ? ['idempotency_key' => $idempotencyKey]
                        : [];

                    $payment = new Payment(
                        $this->client()->paymentIntents->create($params, $requestOptions)
                    );

                    try {
                        $payment->validate();
                    } catch (LaravelIncompletePayment $exception) {
                        if (! $payment->requiresAction()) {
                            throw $exception;
                        }

                        $paymentIntent = $payment->asStripePaymentIntent();
                        $actionUrl = Arr::get($paymentIntent->toArray(), 'next_action.redirect_to_url.url');

                        throw PaymentActionRequired::create(
                            'stripe',
                            (string) $paymentIntent->id,
                            $payment->clientSecret(),
                            is_string($actionUrl) && $actionUrl !== '' ? $actionUrl : null,
                        );
                    }

                    return $payment;
                }

                $params['automatic_payment_methods'] = ['enabled' => true];
                unset($params['payment_method_types']);

                $requestOptions = $idempotencyKey !== null
                    ? ['idempotency_key' => $idempotencyKey]
                    : [];

                return new Payment(
                    $this->client()->paymentIntents->create($params, $requestOptions)
                );
            },
        );

        return new StripePayment($payment);
    }

    /**
     * Refund a payment.
     *
     * @param  int|null  $amount  Amount to refund in cents (null for full refund)
     */
    public function refund(string $paymentId, ?int $amount = null, ?string $idempotencyKey = null): mixed
    {
        ActionGuard::nonEmptyString($paymentId, 'payment ID');
        $paymentId = mb_trim($paymentId);
        $idempotencyKey = is_string($idempotencyKey) && mb_trim($idempotencyKey) !== '' ? mb_trim($idempotencyKey) : null;

        if ($amount !== null && $amount <= 0) {
            throw new InvalidArgumentException('Refund amount must be a positive integer in minor units.');
        }

        $maximum = max(1, (int) config('cashier.billing.max_amount_minor', 100_000_000));

        if ($amount !== null && $amount > $maximum) {
            throw new InvalidArgumentException(sprintf('Refund amount must not exceed %d minor units.', $maximum));
        }

        $ownerMode = $this->cashierOwnerModeEnabled();
        $owner = null;

        if ($ownerMode) {
            $ownerScopeConfig = $this->cashierOwnerScopeConfig();

            if ($ownerScopeConfig === null) {
                throw new AuthorizationException('Payment is not accessible without a billable owner mapping.');
            }

            $owner = BillingOwnerScope::resolveOwner($ownerScopeConfig);

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                throw new AuthorizationException('Payment is not accessible without an owner context.');
            }
        }

        return PaymentOperationLimiter::run(
            $this->name(),
            'refund',
            'payment:' . $paymentId,
            function () use ($paymentId, $amount, $ownerMode, $idempotencyKey): StripePayment {
                if ($ownerMode) {
                    $payment = $this->client()->paymentIntents->retrieve($paymentId);

                    if (! $this->stripeCustomerBelongsToCurrentOwner($payment->customer ?? null)) {
                        throw new AuthorizationException('Payment is not accessible in the current owner scope.');
                    }
                }

                $parameters = ['payment_intent' => $paymentId];

                if ($amount !== null) {
                    $parameters['amount'] = $amount;
                }

                $requestOptions = $idempotencyKey !== null ? ['idempotency_key' => $idempotencyKey] : [];

                $this->client()->refunds->create($parameters, $requestOptions);

                $payment = $this->client()->paymentIntents->retrieve($paymentId);

                return new StripePayment(new Payment($payment));
            },
        );
    }

    public function subscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract
    {
        ActionGuard::assertBillableInScope($billable);

        return new StripeSubscriptionBuilder($billable, $type, $prices);
    }

    public function checkout(BillableContract $billable): CheckoutBuilderContract
    {
        ActionGuard::assertBillableInScope($billable);

        return new StripeCheckoutBuilder($this, $billable);
    }

    public function retrieveCheckout(string $sessionId): ?CheckoutContract
    {
        try {
            $session = $this->client()->checkout->sessions->retrieve($sessionId);

            if (! $this->stripeCustomerBelongsToCurrentOwner($session->customer ?? null)) {
                $this->logCrossOwnerBlocked('checkout session', $sessionId);

                return null;
            }

            return new Stripe\StripeCheckout($session);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }

            throw GatewayRetrievalException::create('stripe', 'checkout session', $sessionId, $e);
        } catch (Throwable $e) {
            throw GatewayRetrievalException::create('stripe', 'checkout session', $sessionId, $e);
        }
    }

    public function retrieveSubscription(string $subscriptionId): ?SubscriptionContract
    {
        $subscriptionId = mb_trim($subscriptionId);

        if ($subscriptionId === '') {
            return null;
        }

        try {
            $subscriptionModel = Cashier::$subscriptionModel;

            if (! class_exists($subscriptionModel) || ! is_subclass_of($subscriptionModel, Model::class)) {
                return null;
            }

            /** @var class-string<Model> $subscriptionModel */
            $model = new $subscriptionModel;

            if (! $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
                return null;
            }

            $subscription = OwnerScopedQuery::apply($model->newQuery())
                ->with('items')
                ->where('stripe_id', $subscriptionId)
                ->first();

            return $subscription === null ? null : new StripeSubscription($subscription);
        } catch (Throwable $e) {
            throw GatewayRetrievalException::create('stripe', 'subscription', $subscriptionId, $e);
        }
    }

    public function retrievePayment(string $paymentId): ?PaymentContract
    {
        try {
            $paymentIntent = $this->client()->paymentIntents->retrieve($paymentId);

            if (! $this->stripeCustomerBelongsToCurrentOwner($paymentIntent->customer ?? null)) {
                $this->logCrossOwnerBlocked('payment', $paymentId);

                return null;
            }

            return new StripePayment(new Payment($paymentIntent));
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }

            throw GatewayRetrievalException::create('stripe', 'payment', $paymentId, $e);
        } catch (Throwable $e) {
            throw GatewayRetrievalException::create('stripe', 'payment', $paymentId, $e);
        }
    }

    public function retrieveInvoice(string $invoiceId): ?InvoiceContract
    {
        try {
            $invoice = $this->client()->invoices->retrieve($invoiceId);

            if (! $this->stripeCustomerBelongsToCurrentOwner($invoice->customer ?? null)) {
                $this->logCrossOwnerBlocked('invoice', $invoiceId);

                return null;
            }

            return new StripeInvoice($invoice);
        } catch (InvalidRequestException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }

            throw GatewayRetrievalException::create('stripe', 'invoice', $invoiceId, $e);
        } catch (Throwable $e) {
            throw GatewayRetrievalException::create('stripe', 'invoice', $invoiceId, $e);
        }
    }

    /**
     * Record an ownership denial so it is distinguishable from a 404.
     *
     * The null return contract is preserved; the distinction lives in the
     * security log, not the return value.
     */
    private function logCrossOwnerBlocked(string $resource, string $identifier): void
    {
        Log::warning('Cashier blocked a cross-owner gateway retrieval.', [
            'gateway' => $this->name(),
            'resource' => $resource,
            'identifier' => $identifier,
        ]);
    }

    private function stripeCustomerBelongsToCurrentOwner(mixed $customer): bool
    {
        $customerId = is_string($customer) ? $customer : data_get($customer, 'id');

        if (! is_string($customerId) || mb_trim($customerId) === '') {
            return false;
        }

        return $this->resolveBillableByGatewayId(mb_trim($customerId)) instanceof BillableContract;
    }

    private function canonicalStripeCustomerId(BillableContract $billable): ?string
    {
        $customerId = $billable->gatewayId('stripe');

        return is_string($customerId) && mb_trim($customerId) !== '' ? mb_trim($customerId) : null;
    }

    private function stripePaymentMethodAttachedTo(PaymentMethod $paymentMethod, string $customerId): bool
    {
        $attachedCustomer = $paymentMethod->asStripePaymentMethod()->customer;
        $attachedCustomerId = is_string($attachedCustomer) ? $attachedCustomer : data_get($attachedCustomer, 'id');

        return is_string($attachedCustomerId) && mb_trim($attachedCustomerId) === $customerId;
    }

    /**
     * Get all subscriptions for a customer.
     *
     * @return Collection<int, SubscriptionContract>
     */
    public function subscriptions(BillableContract $billable, ?int $limit = null): Collection
    {
        ActionGuard::assertBillableInScope($billable);

        $limit = min(201, max(1, $limit ?? self::DEFAULT_LIST_LIMIT));
        $subscriptionsRelation = $this->nativeSubscriptionsRelation($billable, Subscription::class);

        if ($subscriptionsRelation === null) {
            return collect();
        }

        $subscriptions = $subscriptionsRelation
            ->with('items')
            ->limit($limit)
            ->get()
            ->map(fn ($subscription) => new StripeSubscription($subscription))
            ->values();

        /** @var Collection<int, SubscriptionContract> $subscriptions */
        return $subscriptions;
    }

    /**
     * Get all invoices for a customer.
     *
     * @param  bool|array<string, mixed>  $parameters  Either includePending bool or parameters array
     * @return Collection<int, InvoiceContract>
     */
    public function invoices(BillableContract $billable, bool | array $parameters = false): Collection
    {
        ActionGuard::assertBillableInScope($billable);

        if (! $this->nativeReadSupported($billable, 'invoices')) {
            return collect();
        }

        $includePending = is_bool($parameters) ? $parameters : (bool) ($parameters['include_pending'] ?? false);
        $invoiceParameters = is_array($parameters) ? $parameters : [];
        $limit = min(201, max(1, (int) ($invoiceParameters['limit'] ?? self::DEFAULT_LIST_LIMIT)));
        unset($invoiceParameters['include_pending']);
        if (! $includePending) {
            if (isset($invoiceParameters['status']) && $invoiceParameters['status'] !== 'paid') {
                return collect();
            }

            $invoiceParameters['status'] = 'paid';
        }

        $cursorKey = isset($invoiceParameters['ending_before']) ? 'ending_before' : 'starting_after';
        $invoices = collect();

        while ($invoices->count() < $limit) {
            $pageSize = min(100, $limit - $invoices->count());
            $invoiceParameters['limit'] = $pageSize;

            $rawInvoices = $this->callBillableMethod($billable, 'invoices', [$includePending, $invoiceParameters]);

            if (! is_iterable($rawInvoices)) {
                break;
            }

            /** @var iterable<int, mixed> $rawInvoices */
            $page = collect($rawInvoices)
                ->take($pageSize)
                ->map(fn ($invoice) => new StripeInvoice($invoice instanceof CashierInvoice ? $invoice : $invoice->asStripeInvoice()))
                ->values();

            if ($page->isEmpty()) {
                break;
            }

            $cursor = ($cursorKey === 'ending_before' ? $page->first() : $page->last())->id();

            if ($cursor === ($invoiceParameters[$cursorKey] ?? null)) {
                break;
            }

            $invoices = $cursorKey === 'ending_before'
                ? $page->concat($invoices)
                : $invoices->concat($page);

            if ($page->count() < $pageSize) {
                break;
            }

            $invoiceParameters[$cursorKey] = $cursor;
        }

        $invoices = $invoices->values();

        /** @var Collection<int, InvoiceContract> $invoices */
        return $invoices;
    }

    /**
     * Get all payment methods for a customer.
     *
     * @param  string|null  $type  Filter by payment method type (e.g., 'card')
     * @return Collection<int, PaymentMethodContract>
     */
    public function paymentMethods(BillableContract $billable, ?string $type = null): Collection
    {
        ActionGuard::assertBillableInScope($billable);

        if (! $this->nativeReadSupported($billable, 'payment_methods')) {
            return collect();
        }

        $customerId = $this->canonicalStripeCustomerId($billable);

        if ($customerId === null) {
            return collect();
        }

        $arguments = $type === null ? [] : [$type];

        $rawPaymentMethods = $this->callBillableMethod($billable, 'paymentMethods', $arguments);

        if (! is_iterable($rawPaymentMethods)) {
            return collect();
        }

        /** @var iterable<int, mixed> $rawPaymentMethods */
        $paymentMethods = collect($rawPaymentMethods)
            ->filter(fn ($paymentMethod): bool => $paymentMethod instanceof PaymentMethod
                && $this->stripePaymentMethodAttachedTo($paymentMethod, $customerId))
            ->map(fn ($paymentMethod) => new StripePaymentMethod($paymentMethod, $billable))
            ->values();

        /** @var Collection<int, PaymentMethodContract> $paymentMethods */
        return $paymentMethods;
    }

    public function findPaymentMethod(BillableContract $billable, string $paymentMethodId): ?PaymentMethodContract
    {
        ActionGuard::assertBillableInScope($billable);

        $paymentMethodId = mb_trim($paymentMethodId);
        $customerId = $this->canonicalStripeCustomerId($billable);

        if ($paymentMethodId === '' || $customerId === null || ! $this->nativeReadSupported($billable, 'payment_methods', 'findPaymentMethod')) {
            return null;
        }

        try {
            $paymentMethod = $this->callBillableMethod($billable, 'findPaymentMethod', [$paymentMethodId]);
        } catch (Throwable) {
            return null;
        }

        if (! $paymentMethod instanceof PaymentMethod || ! $this->stripePaymentMethodAttachedTo($paymentMethod, $customerId)) {
            return null;
        }

        if ($paymentMethod->asStripePaymentMethod()->id !== $paymentMethodId) {
            return null;
        }

        return new StripePaymentMethod($paymentMethod, $billable);
    }

    public function defaultPaymentMethod(BillableContract $billable): ?PaymentMethodContract
    {
        ActionGuard::assertBillableInScope($billable);

        $customerId = $this->canonicalStripeCustomerId($billable);

        if ($customerId === null || ! $this->nativeReadSupported($billable, 'payment_methods', 'defaultPaymentMethod')) {
            return null;
        }

        $paymentMethod = $this->callBillableMethod($billable, 'defaultPaymentMethod');

        if (! $paymentMethod instanceof PaymentMethod || ! $this->stripePaymentMethodAttachedTo($paymentMethod, $customerId)) {
            return null;
        }

        return new StripePaymentMethod($paymentMethod, $billable);
    }

    /**
     * Create a setup intent for adding payment methods.
     *
     * @param  array<string, mixed>  $options
     */
    public function createSetupIntent(BillableContract $billable, array $options = []): mixed
    {
        ActionGuard::assertBillableInScope($billable);

        $options = Arr::except($options, ['customer']);
        $customerId = $this->canonicalStripeCustomerId($billable);

        if ($customerId === null) {
            throw new RuntimeException('Stripe setup intent requires a linked Stripe customer.');
        }

        $options['customer'] = $customerId;

        return $this->callBillableMethod($billable, 'createSetupIntent', [$options]);
    }

    /**
     * Verify a webhook signature.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public function verifyWebhookSignature(string $payload, array | HeaderBag $headers): bool
    {
        $signature = WebhookHeaders::from($headers)->single('Stripe-Signature');
        $secret = $this->webhookSecret();

        if ($signature === null || ! is_string($secret) || $secret === '') {
            return false;
        }

        try {
            Webhook::constructEvent($payload, $signature, $secret);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Handle a verified webhook request.
     *
     * The signature is verified against the raw request body before the
     * Cashier webhook controller runs.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public function handleWebhook(string $payload, array | HeaderBag $headers = []): mixed
    {
        return VerifiedWebhookHandler::handle(
            $this->name(),
            $payload,
            $headers,
            fn (string $rawPayload, array | HeaderBag $webhookHeaders): bool => $this->verifyWebhookSignature($rawPayload, $webhookHeaders),
            fn (array $verifiedPayload) => $this->dispatchVerifiedWebhook($payload, $headers),
            function (array $verifiedPayload): void {
                $this->assertWebhookEventAllowed($verifiedPayload);
            },
        );
    }

    /**
     * Re-fetch a webhook event from the Stripe API and replay it.
     */
    public function replayWebhookEvent(string $eventId): mixed
    {
        $payload = $this->fetchWebhookEvent($eventId);

        return VerifiedWebhookHandler::handleVerified(
            $this->name(),
            $payload,
            fn (array $verifiedPayload) => $this->dispatchVerifiedWebhookPayload($verifiedPayload),
            function (array $verifiedPayload): void {
                $this->assertWebhookEventAllowed($verifiedPayload);
            },
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertWebhookEventAllowed(array $payload): void
    {
        $type = $this->parseWebhookEventType($payload);

        if (! $this->cashierOwnerModeEnabled()) {
            return;
        }

        $ownerScopeConfig = $this->cashierOwnerScopeConfig();

        if ($ownerScopeConfig === null) {
            throw new AuthorizationException('Stripe webhook event is not accessible without a billable owner mapping.');
        }

        $owner = BillingOwnerScope::resolveOwner($ownerScopeConfig);

        if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
            throw new AuthorizationException('Stripe webhook event is not accessible without an owner context.');
        }

        $customerId = $this->webhookCustomerId($payload, $type);

        if ($customerId === null) {
            throw new AuthorizationException('Stripe webhook event is not bound to a customer.');
        }

        $billable = $this->resolveBillableByGatewayId($customerId);

        if (! $billable instanceof BillableContract
            || ! $billable instanceof Model
            || ! BillingOwnerScope::billableMatchesOwner($billable, $owner, $ownerScopeConfig)) {
            throw new AuthorizationException('Stripe webhook event is not accessible in the current owner scope.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parseWebhookEventType(array $payload): string
    {
        $type = $payload['type'] ?? null;

        if (! is_string($type) || mb_trim($type) === '') {
            throw WebhookVerificationException::invalidPayload($this->name());
        }

        return mb_trim($type);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookCustomerId(array $payload, string $type): ?string
    {
        $data = $payload['data'] ?? null;
        $object = is_array($data) ? ($data['object'] ?? null) : null;

        if (! is_array($object)) {
            return null;
        }

        $customer = $object['customer'] ?? null;
        $customerId = is_string($customer)
            ? $customer
            : (is_array($customer) ? ($customer['id'] ?? null) : null);

        if (is_string($customerId) && mb_trim($customerId) !== '') {
            return mb_trim($customerId);
        }

        if (! str_starts_with($type, 'customer.')) {
            return null;
        }

        $objectId = $object['id'] ?? null;

        return is_string($objectId) && mb_trim($objectId) !== '' ? mb_trim($objectId) : null;
    }

    /**
     * Re-fetch a webhook event payload from the Stripe API.
     *
     * @return array<string, mixed>
     */
    private function fetchWebhookEvent(string $eventId): array
    {
        try {
            $event = $this->client()->events->retrieve($eventId);
        } catch (ApiErrorException $e) {
            throw GatewayRetrievalException::create('stripe', 'webhook event', $eventId, $e);
        }

        /** @var array<string, mixed> $payload */
        $payload = $event->toArray();

        return $payload;
    }

    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    private function dispatchVerifiedWebhook(string $rawPayload, array | HeaderBag $headers): mixed
    {
        $signature = WebhookHeaders::from($headers)->single('Stripe-Signature');
        $server = $signature !== null ? ['HTTP_STRIPE_SIGNATURE' => $signature] : [];

        $request = Request::create('/', 'POST', [], [], [], $server, $rawPayload);

        return app(WebhookController::class)->handleWebhook($request);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchVerifiedWebhookPayload(array $payload): mixed
    {
        $request = Request::create(
            '/',
            'POST',
            [],
            [],
            [],
            [],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );

        return app(WebhookController::class)->handleWebhook($request);
    }

    /**
     * Get the customer portal URL.
     *
     * @param  array<string, mixed>  $options
     */
    public function customerPortalUrl(BillableContract $billable, string $returnUrl, array $options = []): string
    {
        $session = $this->createBillingPortalSession($billable, $returnUrl, $options);
        $url = data_get($session, 'url');

        if (! is_string($url) || $url === '') {
            throw new RuntimeException('Stripe billing portal session did not return a URL.');
        }

        return $url;
    }

    /**
     * Create a billing portal session.
     *
     * @param  array<string, mixed>  $options
     */
    public function createBillingPortalSession(BillableContract $billable, string $returnUrl, array $options = []): mixed
    {
        ActionGuard::assertBillableInScope($billable);

        $customerId = $billable->gatewayId('stripe');

        if ($customerId === null || mb_trim($customerId) === '') {
            throw new RuntimeException('Stripe billing portal requires a linked Stripe customer.');
        }

        return $this->client()->billingPortal->sessions->create(array_merge(
            Arr::except($options, ['customer', 'return_url']),
            [
                'customer' => $customerId,
                'return_url' => $returnUrl,
            ],
        ));
    }

    /**
     * List all plans/prices.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function prices(array $parameters = []): Collection
    {
        $prices = $this->client()->prices->all($parameters);

        $data = $prices->data;

        return collect($data);
    }

    /**
     * List all products.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function products(array $parameters = []): Collection
    {
        $products = $this->client()->products->all($parameters);

        $data = $products->data;

        return collect($data);
    }

    public function price(string $priceId): mixed
    {
        return $this->client()->prices->retrieve($priceId);
    }

    public function product(string $productId): mixed
    {
        return $this->client()->products->retrieve($productId);
    }
}
