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
use AIArmada\Cashier\Drivers\Chip\ChipCheckoutBuilder;
use AIArmada\Cashier\Drivers\Chip\ChipCustomer;
use AIArmada\Cashier\Drivers\Chip\ChipPayment;
use AIArmada\Cashier\Drivers\Chip\ChipPaymentMethod;
use AIArmada\Cashier\Drivers\Chip\ChipSubscription;
use AIArmada\Cashier\Drivers\Chip\ChipSubscriptionBuilder;
use AIArmada\Cashier\Exceptions\GatewayRetrievalException;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\NativeMethodOrigin;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\Cashier\Support\VerifiedWebhookHandler;
use AIArmada\Cashier\Support\WebhookHeaders;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscriptionModel;
use AIArmada\CashierChip\Invoice\Invoice;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Exceptions\ChipApiException;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

/**
 * CHIP payment gateway implementation.
 *
 * This gateway wraps the cashier-chip package for CHIP functionality,
 * providing a unified interface compatible with the multi-gateway system.
 */
class ChipGateway extends AbstractGateway
{
    public function name(): string
    {
        return 'chip';
    }

    public function toSubscriptionContract(mixed $subscription): SubscriptionContract
    {
        if (! $subscription instanceof ChipSubscriptionModel) {
            throw new InvalidArgumentException('CHIP subscriptions must wrap the configured cashier-chip subscription model.');
        }

        return new ChipSubscription($subscription);
    }

    public function client(): ChipCollectService
    {
        return CashierChip::chip();
    }

    public function customer(BillableContract $billable): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        return new ChipCustomer($billable);
    }

    protected function resolveBillableByGatewayId(string $gatewayId): ?BillableContract
    {
        $gatewayId = mb_trim($gatewayId);

        if ($gatewayId === '') {
            return null;
        }

        if (! $this->cashierOwnerModeEnabled()) {
            $billable = CashierChip::findBillable($gatewayId);

            return $billable instanceof BillableContract ? $billable : null;
        }

        $ownerScopeConfig = $this->cashierOwnerScopeConfig();

        if ($ownerScopeConfig === null) {
            return null;
        }

        $owner = BillingOwnerScope::resolveOwner($ownerScopeConfig);

        if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
            return null;
        }

        $ownerReference = $owner === null ? null : EloquentRecordReference::fromModel($owner);
        $link = CashierChip::chipCustomerDirectory()->findByChipCustomerId($gatewayId, $ownerReference);

        if ($link === null) {
            return null;
        }

        if ($owner === null) {
            if ($link->owner !== null) {
                return null;
            }
        } elseif ($link->owner === null || $ownerReference === null || ! $link->owner->equals($ownerReference)) {
            return null;
        }

        try {
            $billable = EloquentRecordReference::resolve($link->subject);
        } catch (InvalidArgumentException | ModelNotFoundException) {
            return null;
        }

        if (! $billable instanceof BillableContract || ! $billable->exists) {
            return null;
        }

        $expectedModel = $this->billableModel();

        if (! $billable instanceof $expectedModel) {
            return null;
        }

        if (! BillingOwnerScope::billableMatchesOwner($billable, $owner, $ownerScopeConfig)) {
            return null;
        }

        return $billable;
    }

    /**
     * Create or get a customer on CHIP.
     *
     * @param  array<string, mixed>  $options
     */
    public function createCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $chipCustomer = $this->callBillableMethod($billable, 'createOrGetChipCustomer', [$options]);

        return new ChipCustomer($billable, $chipCustomer);
    }

    /**
     * Update customer on CHIP.
     *
     * @param  array<string, mixed>  $options
     */
    public function updateCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $chipCustomer = $this->callBillableMethod($billable, 'updateChipCustomer', [$options]);

        return new ChipCustomer($billable, $chipCustomer);
    }

    /**
     * Sync customer information to CHIP.
     *
     * @param  array<string, mixed>  $options
     */
    public function syncCustomer(BillableContract $billable, array $options = []): CustomerContract
    {
        ActionGuard::assertBillableInScope($billable);

        $chipCustomer = $this->callBillableMethod($billable, 'syncChipCustomerDetails');

        return new ChipCustomer($billable, $chipCustomer);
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
        NativeMethodOrigin::assertNotProvidedByAny($billable, 'charge', ['stripe']);

        $payment = PaymentOperationLimiter::run(
            $this->name(),
            'charge',
            $billable,
            fn (): mixed => $this->callBillableMethod($billable, 'charge', [$amount, $paymentMethod, $options]),
        );

        return new ChipPayment($payment);
    }

    /**
     * Refund a payment.
     *
     * @param  int|null  $amount  Amount to refund in cents (null for full refund)
     */
    public function refund(string $paymentId, ?int $amount = null, ?string $idempotencyKey = null): mixed
    {
        ActionGuard::optionalBoundedAmount($amount, 'refund amount');
        $idempotencyKey = is_string($idempotencyKey) && mb_trim($idempotencyKey) !== '' ? mb_trim($idempotencyKey) : null;

        $purchase = $this->runPurchaseOperation(
            'refund',
            $paymentId,
            fn (?PurchaseData $purchase): mixed => $this->client()->refundPurchase($paymentId, $amount, $idempotencyKey),
            fetchPurchase: $this->cashierOwnerScopingEnabled(),
        );

        if ($purchase instanceof PaymentData) {
            return new ChipPayment($purchase);
        }

        return new ChipPayment(new Payment($purchase));
    }

    public function subscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract
    {
        ActionGuard::assertBillableInScope($billable);

        return new ChipSubscriptionBuilder($billable, $type, $prices);
    }

    public function checkout(BillableContract $billable): CheckoutBuilderContract
    {
        ActionGuard::assertBillableInScope($billable);

        return new ChipCheckoutBuilder($this, $billable);
    }

    /**
     * Retrieve a checkout session (purchase).
     */
    public function retrieveCheckout(string $sessionId): ?CheckoutContract
    {
        try {
            $purchase = $this->client()->getPurchase($sessionId);

            if (! $this->purchaseBelongsToCurrentBillable($purchase)) {
                $this->logCrossOwnerBlocked('checkout session', $sessionId);

                return null;
            }

            return new Chip\ChipCheckout($purchase);
        } catch (Throwable $e) {
            if ($this->isNotFoundException($e)) {
                return null;
            }

            Log::warning('Failed to retrieve CHIP checkout', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);

            throw GatewayRetrievalException::create('chip', 'checkout session', $sessionId, $e);
        }
    }

    /**
     * Retrieve a subscription.
     * Note: CHIP doesn't have native subscriptions, so we look up locally.
     */
    public function retrieveSubscription(string $subscriptionId): ?SubscriptionContract
    {
        if (! Str::isUuid($subscriptionId)) {
            return null;
        }

        try {
            $subscriptionQuery = OwnerScopedQuery::apply(CashierChip::$subscriptionModel::query());
            $subscription = $subscriptionQuery->whereKey($subscriptionId)->first();

            if (! $subscription) {
                return null;
            }

            return new ChipSubscription($subscription);
        } catch (Throwable $e) {
            Log::warning('Failed to retrieve CHIP subscription', [
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);

            throw GatewayRetrievalException::create('chip', 'subscription', $subscriptionId, $e);
        }
    }

    /**
     * Retrieve a payment (purchase).
     */
    public function retrievePayment(string $paymentId): ?PaymentContract
    {
        try {
            $purchase = $this->client()->getPurchase($paymentId);

            if (! $this->purchaseBelongsToCurrentBillable($purchase)) {
                $this->logCrossOwnerBlocked('payment', $paymentId);

                return null;
            }

            return new ChipPayment(new Payment($purchase));
        } catch (Throwable $e) {
            if ($this->isNotFoundException($e)) {
                return null;
            }

            Log::warning('Failed to retrieve CHIP payment', [
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            throw GatewayRetrievalException::create('chip', 'payment', $paymentId, $e);
        }
    }

    /**
     * Retrieve an invoice.
     * Note: CHIP uses purchases for invoices.
     */
    public function retrieveInvoice(string $invoiceId): ?InvoiceContract
    {
        try {
            $purchase = $this->client()->getPurchase($invoiceId);

            if (! $this->purchaseBelongsToCurrentBillable($purchase)) {
                $this->logCrossOwnerBlocked('invoice', $invoiceId);

                return null;
            }

            return new Chip\ChipInvoice($purchase);
        } catch (Throwable $e) {
            if ($this->isNotFoundException($e)) {
                return null;
            }

            Log::warning('Failed to retrieve CHIP invoice', [
                'invoice_id' => $invoiceId,
                'error' => $e->getMessage(),
            ]);

            throw GatewayRetrievalException::create('chip', 'invoice', $invoiceId, $e);
        }
    }

    private function purchaseBelongsToCurrentBillable(PurchaseData $purchase): bool
    {
        $clientId = $purchase->getClientId();

        if ($clientId === null || mb_trim($clientId) === '') {
            return false;
        }

        try {
            return $this->resolveBillableByGatewayId(mb_trim($clientId)) instanceof BillableContract;
        } catch (Throwable) {
            return false;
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

    private function isNotFoundException(Throwable $e): bool
    {
        if ((int) $e->getCode() === 404) {
            return true;
        }

        if (method_exists($e, 'getStatusCode') && (int) $e->getStatusCode() === 404) {
            return true;
        }

        return $e instanceof ChipApiException
            && $e->getStatusCode() === 404;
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
        $subscriptionsRelation = $this->nativeSubscriptionsRelation($billable, CashierChip::$subscriptionModel);

        if ($subscriptionsRelation === null) {
            return collect();
        }

        $subscriptions = $subscriptionsRelation
            ->with('items')
            ->limit($limit)
            ->get()
            ->map(fn ($subscription) => new ChipSubscription($subscription))
            ->values();

        /** @var Collection<int, SubscriptionContract> $subscriptions */
        return $subscriptions;
    }

    /**
     * Get all invoices for a customer.
     * Note: For CHIP, this returns purchase history.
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

        $limit = min(201, max(1, (int) (is_array($parameters) ? ($parameters['limit'] ?? self::DEFAULT_LIST_LIMIT) : self::DEFAULT_LIST_LIMIT)));
        $rawInvoices = $this->callBillableMethod($billable, 'invoices', [$limit]);

        if (! is_iterable($rawInvoices)) {
            return collect();
        }

        /** @var iterable<int, mixed> $rawInvoices */
        $invoices = collect($rawInvoices)
            ->take($limit)
            ->map(fn ($invoice) => new Chip\ChipInvoice($invoice instanceof Invoice ? $invoice->asChipPurchase() : $invoice))
            ->values();

        /** @var Collection<int, InvoiceContract> $invoices */
        return $invoices;
    }

    /**
     * Get all payment methods (recurring tokens) for a customer.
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

        $rawPaymentMethods = $this->callBillableMethod($billable, 'paymentMethods');

        if (! is_iterable($rawPaymentMethods)) {
            return collect();
        }

        /** @var iterable<int, mixed> $rawPaymentMethods */
        $paymentMethods = collect($rawPaymentMethods)
            ->map(fn ($paymentMethod) => new ChipPaymentMethod($paymentMethod, $billable))
            ->values();

        /** @var Collection<int, PaymentMethodContract> $paymentMethods */
        return $paymentMethods;
    }

    public function findPaymentMethod(BillableContract $billable, string $paymentMethodId): ?PaymentMethodContract
    {
        ActionGuard::assertBillableInScope($billable);

        if (mb_trim($paymentMethodId) === '' || ! $this->nativeReadSupported($billable, 'payment_methods', 'findPaymentMethod')) {
            return null;
        }

        $paymentMethod = $this->callBillableMethod($billable, 'findPaymentMethod', [$paymentMethodId]);

        if (! $paymentMethod) {
            return null;
        }

        $method = new ChipPaymentMethod($paymentMethod, $billable);

        return $method->id() === $paymentMethodId ? $method : null;
    }

    public function defaultPaymentMethod(BillableContract $billable): ?PaymentMethodContract
    {
        ActionGuard::assertBillableInScope($billable);

        if (! $this->nativeReadSupported($billable, 'payment_methods', 'defaultPaymentMethod')) {
            return null;
        }

        $paymentMethod = $this->callBillableMethod($billable, 'defaultPaymentMethod');

        if (! $paymentMethod) {
            return null;
        }

        return new ChipPaymentMethod($paymentMethod, $billable);
    }

    /**
     * Create a setup purchase for adding payment methods.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws InvalidArgumentException
     */
    public function createSetupIntent(BillableContract $billable, array $options = []): mixed
    {
        ActionGuard::assertBillableInScope($billable);

        $idempotencyKey = $options['idempotency_key'] ?? null;

        if (! is_string($idempotencyKey) || mb_trim($idempotencyKey) === '') {
            throw new InvalidArgumentException(
                'An idempotency_key option is required when creating a CHIP setup intent.',
            );
        }

        $options['idempotency_key'] = mb_trim($idempotencyKey);

        // CHIP uses a zero-amount purchase with skip_capture for setup
        return $this->callBillableMethod($billable, 'createSetupPurchase', [$options]);
    }

    /**
     * Verify a webhook signature.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public function verifyWebhookSignature(string $payload, array | HeaderBag $headers): bool
    {
        $signature = WebhookHeaders::from($headers)->single('X-Signature');

        if ($signature === null) {
            return false;
        }

        try {
            $request = Request::create('/', 'POST', [], [], [], [
                'HTTP_X_SIGNATURE' => $signature,
            ], $payload);

            return app(WebhookService::class)->verifySignature($request);
        } catch (Throwable $e) {
            Log::error('CHIP webhook verification failed', [
                'exception' => $e::class,
            ]);

            return false;
        }
    }

    /**
     * Handle a verified webhook request.
     *
     * The signature is verified against the raw request body before the
     * CHIP dispatcher runs.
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
            fn (array $verifiedPayload): mixed => $this->dispatchVerifiedWebhook($verifiedPayload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchVerifiedWebhook(array $payload): mixed
    {
        $event = $payload['event_type'] ?? null;

        if (! is_string($event) || $event === '') {
            throw new InvalidArgumentException('CHIP webhook payload must contain an event_type.');
        }

        return app(DispatchChipWebhookAction::class)->execute($event, $payload);
    }

    public function brandId(): string
    {
        return $this->getConfig('brand_id', $this->client()->getBrandId());
    }

    /**
     * Get available payment methods.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function availablePaymentMethods(array $filters = []): array
    {
        return $this->client()->getPaymentMethods($filters);
    }

    public function cancelPurchase(string $purchaseId): mixed
    {
        return $this->runPurchaseOperation(
            'cancel_purchase',
            $purchaseId,
            fn (?PurchaseData $purchase): mixed => $this->client()->cancelPurchase($purchaseId),
            fetchPurchase: $this->cashierOwnerScopingEnabled(),
        );
    }

    public function capturePurchase(string $purchaseId, ?int $amount = null): mixed
    {
        ActionGuard::optionalBoundedAmount($amount, 'capture amount');

        return $this->runPurchaseOperation(
            'capture_purchase',
            $purchaseId,
            function (?PurchaseData $purchase) use ($purchaseId, $amount): mixed {
                if ($amount !== null && $purchase !== null && $amount > $purchase->getAmountInCents()) {
                    throw new InvalidArgumentException('Capture amount must not exceed the authorized purchase amount.');
                }

                return $this->client()->capturePurchase($purchaseId, $amount);
            },
            fetchPurchase: $amount !== null || $this->cashierOwnerScopingEnabled(),
        );
    }

    public function releasePurchase(string $purchaseId): mixed
    {
        return $this->runPurchaseOperation(
            'release_purchase',
            $purchaseId,
            fn (?PurchaseData $purchase): mixed => $this->client()->releasePurchase($purchaseId),
            fetchPurchase: $this->cashierOwnerScopingEnabled(),
        );
    }

    /**
     * @param  callable(PurchaseData|null): mixed  $callback
     */
    private function runPurchaseOperation(
        string $operation,
        string $purchaseId,
        callable $callback,
        bool $fetchPurchase = false,
    ): mixed {
        ActionGuard::nonEmptyString($purchaseId, 'purchase ID');
        $purchaseId = mb_trim($purchaseId);

        if ($this->cashierOwnerModeEnabled()) {
            $ownerScopeConfig = $this->cashierOwnerScopeConfig();

            if ($ownerScopeConfig === null) {
                throw new AuthorizationException('Purchase is not accessible without a billable owner mapping.');
            }

            $owner = BillingOwnerScope::resolveOwner($ownerScopeConfig);

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                throw new AuthorizationException('Purchase is not accessible without an owner context.');
            }
        }

        return PaymentOperationLimiter::run(
            $this->name(),
            $operation,
            'payment:' . $purchaseId,
            function () use ($purchaseId, $callback, $fetchPurchase): mixed {
                $this->assertLocalPurchaseAccessible($purchaseId);

                $purchase = null;

                if ($fetchPurchase || $this->purchaseOwnerVerificationRequired()) {
                    $purchase = $this->client()->getPurchase($purchaseId);
                }

                if ($purchase !== null
                    && $this->purchaseOwnerVerificationRequired()
                    && ! $this->purchaseBelongsToCurrentBillable($purchase)) {
                    throw new AuthorizationException('Purchase is not accessible in the current owner scope.');
                }

                return $callback($purchase);
            },
        );
    }

    private function purchaseOwnerVerificationRequired(): bool
    {
        return $this->cashierOwnerModeEnabled();
    }

    private function assertLocalPurchaseAccessible(string $purchaseId): void
    {
        $config = BillingOwnerScope::modelOwnerConfig(Purchase::class);

        if ($config?->enabled !== true) {
            return;
        }

        $owner = BillingOwnerScope::resolveOwner($config);

        if (! Str::isUuid($purchaseId) || ($owner === null && ! OwnerContext::isExplicitGlobal())) {
            throw new AuthorizationException('Purchase is not accessible in the current owner scope.');
        }

        $accessible = BillingOwnerScope::constrainQuery(Purchase::query(), $owner, $config)
            ->whereKey($purchaseId)
            ->exists();

        if (! $accessible) {
            throw new AuthorizationException('Purchase is not accessible in the current owner scope.');
        }
    }

    /**
     * Get the customer billing portal URL.
     *
     * CHIP doesn't provide a hosted billing portal like Stripe, so we return
     * the route to our self-hosted billing panel.
     *
     * @param  array<string, mixed>  $options
     */
    public function customerPortalUrl(BillableContract $billable, string $returnUrl, array $options = []): string
    {
        ActionGuard::assertBillableInScope($billable);

        $panelId = $options['panel'] ?? 'billing';
        $allowedPanels = (array) config('cashier.portal.allowed_panels', ['billing']);
        $routeName = "filament.{$panelId}.pages.dashboard";

        if (in_array($panelId, $allowedPanels, true) && Route::has($routeName)) {
            return route($routeName);
        }

        return $this->safeReturnUrl($returnUrl);
    }

    /**
     * Accept only relative URLs and same-host absolute URLs.
     */
    private function safeReturnUrl(string $returnUrl): string
    {
        $hasUnsafeCharacters = preg_match('/[\x00-\x1F\x7F\\\\]/', $returnUrl) === 1;

        if (! $hasUnsafeCharacters && str_starts_with($returnUrl, '/') && ! str_starts_with($returnUrl, '//')) {
            return $returnUrl;
        }

        if ($hasUnsafeCharacters) {
            return url('/');
        }

        $parts = parse_url($returnUrl);
        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);

        if (! is_array($parts)
            || ! in_array(mb_strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || ! is_string($appHost)
            || $appHost === '') {
            return url('/');
        }

        $host = $parts['host'] ?? null;

        if (is_string($host) && mb_strtolower($host) === mb_strtolower($appHost)) {
            return $returnUrl;
        }

        return url('/');
    }
}
