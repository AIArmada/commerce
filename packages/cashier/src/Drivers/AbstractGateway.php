<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\NativeMethodOrigin;
use AIArmada\CashierChip\Concerns\ManagesInvoices as ChipManagesInvoices;
use AIArmada\CashierChip\Concerns\ManagesPaymentMethods as ChipManagesPaymentMethods;
use AIArmada\CashierChip\Concerns\ManagesSubscriptions as ChipManagesSubscriptions;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Laravel\Cashier\Concerns\ManagesInvoices as StripeManagesInvoices;
use Laravel\Cashier\Concerns\ManagesPaymentMethods as StripeManagesPaymentMethods;
use Laravel\Cashier\Concerns\ManagesSubscriptions as StripeManagesSubscriptions;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Abstract base class for payment gateway implementations.
 *
 * This class provides common functionality shared across all gateway
 * implementations, such as money formatting and configuration handling.
 */
abstract class AbstractGateway implements GatewayContract
{
    /**
     * Default cap for unbounded gateway listings.
     */
    public const DEFAULT_LIST_LIMIT = 100;

    /**
     * Native billable traits that prove a provider owns a readable capability.
     *
     * @var array<string, array<string, class-string>>
     */
    private const NATIVE_READ_TRAITS = [
        'subscriptions' => [
            'stripe' => StripeManagesSubscriptions::class,
            'chip' => ChipManagesSubscriptions::class,
        ],
        'invoices' => [
            'stripe' => StripeManagesInvoices::class,
            'chip' => ChipManagesInvoices::class,
        ],
        'payment_methods' => [
            'stripe' => StripeManagesPaymentMethods::class,
            'chip' => ChipManagesPaymentMethods::class,
        ],
    ];

    /**
     * The gateway configuration.
     *
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * Create a new gateway instance.
     *
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    /**
     * Get the gateway name.
     */
    abstract public function name(): string;

    /**
     * Verify a webhook signature.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    abstract public function verifyWebhookSignature(string $payload, array | HeaderBag $headers): bool;

    /**
     * Handle a verified webhook request.
     *
     * Implementations must verify the signature against the raw request body
     * and only process the decoded verified payload.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    abstract public function handleWebhook(string $payload, array | HeaderBag $headers = []): mixed;

    /**
     * Create a new subscription builder (alias).
     */
    abstract public function subscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract;

    /**
     * Get the customer adapter for this gateway.
     */
    abstract public function customer(BillableContract $billable): CustomerContract;

    /**
     * Create a new checkout session builder.
     */
    abstract public function checkout(BillableContract $billable): CheckoutBuilderContract;

    /**
     * Retrieve a checkout session.
     */
    abstract public function retrieveCheckout(string $sessionId): ?CheckoutContract;

    /**
     * Retrieve a subscription.
     */
    abstract public function retrieveSubscription(string $subscriptionId): ?SubscriptionContract;

    /**
     * Retrieve a payment.
     */
    abstract public function retrievePayment(string $paymentId): ?PaymentContract;

    /**
     * Retrieve an invoice.
     */
    abstract public function retrieveInvoice(string $invoiceId): ?InvoiceContract;

    /**
     * Get all subscriptions for a customer.
     *
     * @return Collection<int, SubscriptionContract>
     */
    abstract public function subscriptions(BillableContract $billable, ?int $limit = null): Collection;

    /**
     * Get all invoices for a customer.
     *
     * @param  bool|array<string, mixed>  $parameters  Either includePending bool or parameters array
     * @return Collection<int, InvoiceContract>
     */
    abstract public function invoices(BillableContract $billable, bool | array $parameters = false): Collection;

    /**
     * Get all payment methods for a customer.
     *
     * @param  string|null  $type  Filter by payment method type (e.g., 'card')
     * @return Collection<int, PaymentMethodContract>
     */
    abstract public function paymentMethods(BillableContract $billable, ?string $type = null): Collection;

    /**
     * Find a specific payment method.
     */
    abstract public function findPaymentMethod(BillableContract $billable, string $paymentMethodId): ?PaymentMethodContract;

    /**
     * Get the default payment method for a customer.
     */
    abstract public function defaultPaymentMethod(BillableContract $billable): ?PaymentMethodContract;

    /**
     * Create a charge/payment.
     *
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    abstract public function charge(BillableContract $billable, int $amount, ?string $paymentMethod = null, array $options = []): PaymentContract;

    /**
     * Create a setup intent for adding payment methods.
     *
     * @param  array<string, mixed>  $options
     */
    abstract public function createSetupIntent(BillableContract $billable, array $options = []): mixed;

    /**
     * Sync the customer's information to the gateway.
     *
     * @param  array<string, mixed>  $options
     */
    abstract public function syncCustomer(BillableContract $billable, array $options = []): CustomerContract;

    /**
     * Refund a payment.
     *
     * @param  int|null  $amount  Amount to refund in cents (null for full refund)
     */
    abstract public function refund(string $paymentId, ?int $amount = null): mixed;

    /**
     * Get the underlying gateway client.
     */
    abstract public function client(): mixed;

    /**
     * Get the gateway display name.
     */
    final public function displayName(): string
    {
        return ucfirst($this->name());
    }

    /**
     * Check if the gateway is available.
     */
    final public function isAvailable(): bool
    {
        return true;
    }

    /**
     * Get the default currency.
     */
    final public function currency(): string
    {
        return mb_strtoupper($this->getConfig('currency', 'USD'));
    }

    /**
     * Get the currency locale for formatting.
     */
    final public function currencyLocale(): string
    {
        return $this->getConfig('currency_locale', $this->getLocale());
    }

    /**
     * Format an amount in cents to a displayable string.
     */
    final public function formatAmount(int $amount, ?string $currency = null): string
    {
        $currency = $currency ?? $this->currency();

        return (new Money($amount, new Currency($currency), false))->format();
    }

    /**
     * Determine if the gateway is in test mode.
     */
    final public function isTestMode(): bool
    {
        return (bool) $this->getConfig('test_mode', false);
    }

    /**
     * Get the webhook secret.
     */
    final public function webhookSecret(): ?string
    {
        return $this->getConfig('webhook_secret');
    }

    /**
     * Find a billable by gateway customer ID.
     */
    final public function findBillable(string $gatewayId): ?BillableContract
    {
        return $this->resolveBillableByGatewayId($gatewayId);
    }

    /**
     * Resolve a billable by gateway customer ID.
     */
    protected function resolveBillableByGatewayId(string $gatewayId): ?BillableContract
    {
        $gatewayId = mb_trim($gatewayId);

        if ($gatewayId === '') {
            return null;
        }

        $model = $this->billableModel();

        /** @var Builder<Model> $query */
        $query = $model::query();
        $owner = null;
        $ownerScopeConfig = null;
        $ownerMode = $this->cashierOwnerModeEnabled();

        if ($ownerMode) {
            $ownerScopeConfig = $this->cashierOwnerScopeConfig();

            if ($ownerScopeConfig === null) {
                return null;
            }

            $owner = BillingOwnerScope::resolveOwner($ownerScopeConfig);

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                return null;
            }

            $query = BillingOwnerScope::constrainQuery($query, $owner, $ownerScopeConfig);
        }

        $billable = $query->where($this->gatewayIdColumn(), $gatewayId)->first();

        if (! $billable instanceof BillableContract) {
            return null;
        }

        if ($ownerMode && ! BillingOwnerScope::billableMatchesOwner($billable, $owner, $ownerScopeConfig)) {
            return null;
        }

        return $billable;
    }

    /**
     * The effective owner scope config for the configured billable model.
     */
    protected function cashierOwnerScopeConfig(): ?OwnerScopeConfig
    {
        return BillingOwnerScope::billableOwnerConfig($this->ownerModelOverride());
    }

    /**
     * Determine whether cashier-side owner scoping is enabled.
     */
    protected function cashierOwnerScopingEnabled(): bool
    {
        return $this->cashierOwnerScopeConfig() !== null;
    }

    /**
     * Determine whether owner enforcement applies to this gateway.
     */
    protected function cashierOwnerModeEnabled(): bool
    {
        return BillingOwnerScope::ownerModeEnabled($this->ownerModelOverride());
    }

    /**
     * The per-gateway billable model override, if configured.
     */
    protected function ownerModelOverride(): ?string
    {
        $model = $this->getConfig('model');

        return is_string($model) && mb_trim($model) !== '' ? mb_trim($model) : null;
    }

    /**
     * Create a new subscription builder.
     */
    final public function newSubscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract
    {
        return $this->subscription($billable, $type, $prices);
    }

    /**
     * Find a payment by ID.
     */
    final public function findPayment(string $paymentId): ?PaymentContract
    {
        return $this->retrievePayment($paymentId);
    }

    /**
     * Find an invoice for a billable.
     */
    final public function findInvoice(BillableContract $billable, string $invoiceId): ?InvoiceContract
    {
        ActionGuard::assertBillableInScope($billable);

        $customerId = $billable->gatewayId($this->name());

        if ($customerId === null || mb_trim($customerId) === '') {
            return null;
        }

        $invoice = $this->retrieveInvoice($invoiceId);

        if ($invoice === null || $invoice->customerId() !== $customerId) {
            return null;
        }

        return $invoice;
    }

    /**
     * Determine whether the billable exposes this gateway's native read hook.
     *
     * A model that only uses the other provider's native trait must never be
     * sent through a same-named hook: `invoices()` on a CHIP billable expects
     * an integer limit, while Stripe expects booleans and parameter arrays.
     */
    protected function nativeReadSupported(BillableContract $billable, string $capability, ?string $method = null): bool
    {
        $traits = self::NATIVE_READ_TRAITS[$capability] ?? null;

        if ($traits === null) {
            return true;
        }

        $method ??= $this->nativeHookMethod($capability);

        $origin = NativeMethodOrigin::providerFor($billable, $method);

        if ($origin === 'stripe' || $origin === 'chip') {
            return $origin === $this->name();
        }

        $own = $traits[$this->name()] ?? null;
        $other = collect($traits)
            ->except($this->name())
            ->first();

        $used = class_uses_recursive($billable);

        if ($own !== null && in_array($own, $used, true)) {
            return true;
        }

        if (is_string($other) && in_array($other, $used, true)) {
            return false;
        }

        return method_exists($billable, $method);
    }

    /**
     * Resolve a native subscription relation only when it returns this
     * gateway's subscription model.
     *
     * @param  class-string<Model>  $expectedModel
     * @return Relation<Model, Model, mixed>|null
     */
    protected function nativeSubscriptionsRelation(BillableContract $billable, string $expectedModel): ?Relation
    {
        if (! $this->nativeReadSupported($billable, 'subscriptions') || ! method_exists($billable, 'subscriptions')) {
            return null;
        }

        $relation = $billable->subscriptions();

        if (! $relation instanceof Relation) {
            return null;
        }

        $related = $relation->getRelated();

        if (! $related instanceof $expectedModel) {
            return null;
        }

        return $relation;
    }

    private function nativeHookMethod(string $capability): string
    {
        return match ($capability) {
            'subscriptions' => 'subscriptions',
            'invoices' => 'invoices',
            'payment_methods' => 'paymentMethods',
            default => $capability,
        };
    }

    /**
     * Get a configuration value.
     */
    protected function getConfig(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * Get the locale for formatting.
     */
    protected function getLocale(): string
    {
        return $this->getConfig('locale', config('app.locale', 'en_US'));
    }

    /**
     * Get the billable model class.
     *
     * @return class-string
     */
    protected function billableModel(): string
    {
        $override = $this->getConfig('model');

        return BillingOwnerScope::requireBillableModel(is_string($override) ? $override : null);
    }

    /**
     * Get the gateway ID column name.
     */
    protected function gatewayIdColumn(): string
    {
        return $this->name() . '_id';
    }

    /**
     * Call a gateway-native hook on the billable model.
     *
     * These methods are intentionally not all part of {@see BillableContract}
     * because Stripe and CHIP expose different native signatures. The unified
     * bridge API remains on the contract, while adapters guard and invoke the
     * underlying gateway-specific hooks explicitly.
     *
     * @param  list<mixed>  $arguments
     */
    protected function callBillableMethod(BillableContract $billable, string $method, array $arguments = []): mixed
    {
        if (! method_exists($billable, $method)) {
            throw new RuntimeException(sprintf(
                'Billable model [%s] must define [%s] to use the [%s] gateway.',
                $billable::class,
                $method,
                $this->name(),
            ));
        }

        return $billable->{$method}(...$arguments);
    }
}
