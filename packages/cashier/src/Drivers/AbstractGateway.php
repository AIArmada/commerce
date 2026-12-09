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

abstract class AbstractGateway implements GatewayContract
{
    public const DEFAULT_LIST_LIMIT = 100;

    /**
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
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    abstract public function name(): string;

    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    abstract public function verifyWebhookSignature(string $payload, array | HeaderBag $headers): bool;

    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    abstract public function handleWebhook(string $payload, array | HeaderBag $headers = []): mixed;

    abstract public function subscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract;

    abstract public function customer(BillableContract $billable): CustomerContract;

    abstract public function checkout(BillableContract $billable): CheckoutBuilderContract;

    abstract public function retrieveCheckout(string $sessionId): ?CheckoutContract;

    abstract public function retrieveSubscription(string $subscriptionId): ?SubscriptionContract;

    abstract public function retrievePayment(string $paymentId): ?PaymentContract;

    abstract public function retrieveInvoice(string $invoiceId): ?InvoiceContract;

    /**
     * @return Collection<int, SubscriptionContract>
     */
    abstract public function subscriptions(BillableContract $billable, ?int $limit = null): Collection;

    /**
     * @param  bool|array<string, mixed>  $parameters  Either includePending bool or parameters array
     * @return Collection<int, InvoiceContract>
     */
    abstract public function invoices(BillableContract $billable, bool | array $parameters = false): Collection;

    /**
     * @param  string|null  $type  Filter by payment method type (e.g., 'card')
     * @return Collection<int, PaymentMethodContract>
     */
    abstract public function paymentMethods(BillableContract $billable, ?string $type = null): Collection;

    abstract public function findPaymentMethod(BillableContract $billable, string $paymentMethodId): ?PaymentMethodContract;

    abstract public function defaultPaymentMethod(BillableContract $billable): ?PaymentMethodContract;

    /**
     * @param  int  $amount  Amount in cents
     * @param  array<string, mixed>  $options
     */
    abstract public function charge(BillableContract $billable, int $amount, ?string $paymentMethod = null, array $options = []): PaymentContract;

    /**
     * @param  array<string, mixed>  $options
     */
    abstract public function createSetupIntent(BillableContract $billable, array $options = []): mixed;

    /**
     * @param  array<string, mixed>  $options
     */
    abstract public function syncCustomer(BillableContract $billable, array $options = []): CustomerContract;

    /**
     * @param  int|null  $amount  Amount to refund in cents (null for full refund)
     */
    abstract public function refund(string $paymentId, ?int $amount = null): mixed;

    abstract public function client(): mixed;

    final public function displayName(): string
    {
        return ucfirst($this->name());
    }

    final public function isAvailable(): bool
    {
        return true;
    }

    final public function currency(): string
    {
        return mb_strtoupper($this->getConfig('currency', 'USD'));
    }

    final public function currencyLocale(): string
    {
        return $this->getConfig('currency_locale', $this->getLocale());
    }

    final public function formatAmount(int $amount, ?string $currency = null): string
    {
        $currency = $currency ?? $this->currency();

        return (new Money($amount, new Currency($currency), false))->format();
    }

    final public function isTestMode(): bool
    {
        return (bool) $this->getConfig('test_mode', false);
    }

    final public function webhookSecret(): ?string
    {
        return $this->getConfig('webhook_secret');
    }

    final public function findBillable(string $gatewayId): ?BillableContract
    {
        return $this->resolveBillableByGatewayId($gatewayId);
    }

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

    protected function cashierOwnerScopeConfig(): ?OwnerScopeConfig
    {
        return BillingOwnerScope::billableOwnerConfig($this->ownerModelOverride());
    }

    protected function cashierOwnerScopingEnabled(): bool
    {
        return $this->cashierOwnerScopeConfig() !== null;
    }

    protected function cashierOwnerModeEnabled(): bool
    {
        return BillingOwnerScope::ownerModeEnabled($this->ownerModelOverride());
    }

    protected function ownerModelOverride(): ?string
    {
        $model = $this->getConfig('model');

        return is_string($model) && mb_trim($model) !== '' ? mb_trim($model) : null;
    }

    final public function newSubscription(BillableContract $billable, string $type, string | array $prices = []): SubscriptionBuilderContract
    {
        return $this->subscription($billable, $type, $prices);
    }

    final public function findPayment(string $paymentId): ?PaymentContract
    {
        return $this->retrievePayment($paymentId);
    }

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

    protected function getConfig(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    protected function getLocale(): string
    {
        return $this->getConfig('locale', config('app.locale', 'en_US'));
    }

    /**
     * @return class-string
     */
    protected function billableModel(): string
    {
        $override = $this->getConfig('model');

        return BillingOwnerScope::requireBillableModel(is_string($override) ? $override : null);
    }

    protected function gatewayIdColumn(): string
    {
        return $this->name() . '_id';
    }

    /**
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
