<?php

declare(strict_types=1);

namespace AIArmada\Checkout;

use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cashier\GatewayManager;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\Checkout\Actions\CheckoutFinalizer;
use AIArmada\Checkout\Actions\CheckoutService;
use AIArmada\Checkout\Actions\PaymentAttemptManager;
use AIArmada\Checkout\Actions\SessionDataTransformerResolver;
use AIArmada\Checkout\Contracts\CheckoutInventory;
use AIArmada\Checkout\Contracts\CheckoutSessionLookup;
use AIArmada\Checkout\Contracts\InventoryCompensationInterface;
use AIArmada\Checkout\Drivers\InventoryAdapter;
use AIArmada\Checkout\Drivers\Payment\CashierChipProcessor;
use AIArmada\Checkout\Drivers\Payment\CashierProcessor;
use AIArmada\Checkout\Drivers\Payment\ChipProcessor;
use AIArmada\Checkout\Drivers\Payment\UniversalPaymentGatewayAdapterFactory;
use AIArmada\Checkout\Drivers\PromotionsAdapter;
use AIArmada\Checkout\Drivers\ShippingAdapter;
use AIArmada\Checkout\Drivers\TaxAdapter;
use AIArmada\Checkout\Drivers\VouchersAdapter;
use AIArmada\Checkout\EntryPoints\Listeners\RedeemVouchersOnCheckoutCompleted;
use AIArmada\Checkout\Events\CheckoutCompleted;
use AIArmada\Checkout\Exceptions\MissingPaymentGatewayException;
use AIArmada\Checkout\Queries\CheckoutSessionReader;
use AIArmada\Checkout\Runtime\CheckoutServiceInterface;
use AIArmada\Checkout\Runtime\CheckoutShippingProvider;
use AIArmada\Checkout\Runtime\CheckoutStepRegistryInterface;
use AIArmada\Checkout\Runtime\CheckoutTaxContextResolver;
use AIArmada\Checkout\Runtime\CheckoutTaxProvider;
use AIArmada\Checkout\Runtime\MutableStepRegistryInterface;
use AIArmada\Checkout\Runtime\PaymentGatewayAdapterFactory;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\ScopedCapacityCheckoutProviderInterface;
use AIArmada\Checkout\Runtime\StepContributor;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\Checkout\Services\CheckoutStepRegistry;
use AIArmada\Checkout\Services\PaymentGatewayResolver;
use AIArmada\Checkout\Services\StepExecutor;
use AIArmada\Checkout\Steps\ApplyDiscountsStep;
use AIArmada\Checkout\Steps\CalculatePricingStep;
use AIArmada\Checkout\Steps\CalculateShippingStep;
use AIArmada\Checkout\Steps\CalculateTaxStep;
use AIArmada\Checkout\Steps\CommitScopedCapacityStep;
use AIArmada\Checkout\Steps\CreateOrderStep;
use AIArmada\Checkout\Steps\DispatchDocumentGenerationStep;
use AIArmada\Checkout\Steps\PersistCustomerStep;
use AIArmada\Checkout\Steps\ProcessPaymentStep;
use AIArmada\Checkout\Steps\ReserveInventoryStep;
use AIArmada\Checkout\Steps\ReserveScopedCapacityStep;
use AIArmada\Checkout\Steps\ResolveCustomerStep;
use AIArmada\Checkout\Steps\ValidateCartStep;
use AIArmada\Checkout\Support\CheckoutDiscountCommitmentBuffer;
use AIArmada\Checkout\Support\CheckoutProcessGuard;
use AIArmada\Checkout\Support\CheckoutStepOrderPolicy;
use AIArmada\Checkout\Support\CheckoutWebhookRegistry;
use AIArmada\Checkout\Support\ChipIntegrationRegistrar;
use AIArmada\Checkout\Support\DefaultCheckoutTaxContextResolver;
use AIArmada\Checkout\Support\RegisterTaggedPaymentProcessors;
use AIArmada\Chip\Facades\Chip;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Contracts\Payment\ValidatesWebhookConfiguration;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\ValidatesConfiguration;
use AIArmada\Inventory\InventoryServiceProvider;
use AIArmada\Promotions\PromotionsServiceProvider;
use AIArmada\Tax\TaxServiceProvider;
use AIArmada\Vouchers\VoucherServiceProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookClientServiceProvider;
use Spatie\WebhookClient\WebhookConfigRepository;

final class CheckoutServiceProvider extends PackageServiceProvider
{
    use ValidatesConfiguration;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('checkout')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();

        if (config('checkout.views.enabled', true)) {
            $package->hasViews('checkout');
        }

        if (config('checkout.routes.enabled', true)) {
            $package->hasRoute('checkout');
        }
    }

    public function registeringPackage(): void
    {
        $registerWebhookProvider = static function (WebhookProviderRegistry $registry): void {
            $registry->register('checkout.webhook', 'checkout.owner');
        };

        if ($this->app->bound(WebhookProviderRegistry::class)) {
            $registerWebhookProvider($this->app->make(WebhookProviderRegistry::class));
        }

        $this->app->afterResolving(WebhookProviderRegistry::class, $registerWebhookProvider);

        $this->configureSpatieWebhookClient();
        $this->registerSpatieWebhookClient();
        $this->app->bind(CheckoutSessionLookup::class, CheckoutSessionReader::class);
        $this->app->bind(CheckoutShippingProvider::class, ShippingAdapter::class);
        $this->app->bind(CheckoutTaxContextResolver::class, DefaultCheckoutTaxContextResolver::class);
        $this->app->bind(CheckoutTaxProvider::class, TaxAdapter::class);
        $this->registerStepRegistry();
        $this->app->bind(PaymentGatewayAdapterFactory::class, UniversalPaymentGatewayAdapterFactory::class);
        $this->registerPaymentGatewayResolver();
        $this->app->singleton(CheckoutWebhookRegistry::class);
        $this->registerCheckoutService();
    }

    public function bootingPackage(): void
    {
        $this->configureSpatieWebhookClient();

        $this->validateConfiguration('checkout', [
            'defaults.currency',
        ]);

        $this->validateStepConfiguration();
        $this->validateOwnerConfiguration();

        $this->registerOctaneListeners();
        $this->validateCallbackTokenConfiguration();
        $this->registerDefaultSteps();
        $this->registerOptionalIntegrations();

        $this->app->booted(function (): void {
            $resolver = $this->app->make(PaymentGatewayResolver::class);
            app(RegisterTaggedPaymentProcessors::class)->register($resolver);
            $this->configureSpatieWebhookClient();
            $this->validatePaymentGatewayConfiguration($resolver);
            $this->freezeStepRegistry();
        });
    }

    protected function validateStepConfiguration(): void
    {
        $createOrderEnabled = (bool) config('checkout.steps.enabled.create_order', true);
        $persistCustomerEnabled = (bool) config('checkout.steps.enabled.persist_customer', true);

        if ($createOrderEnabled && ! $persistCustomerEnabled) {
            throw new RuntimeException(
                'Invalid checkout step configuration: step [persist_customer] must be enabled when [create_order] is enabled.'
            );
        }
    }

    /**
     * @return array<string>
     */
    public function provides(): array
    {
        return [
            'checkout',
            CheckoutService::class,
            CheckoutServiceInterface::class,
            CheckoutStepRegistry::class,
            CheckoutStepRegistryInterface::class,
            PaymentGatewayResolver::class,
            PaymentGatewayResolverInterface::class,
        ];
    }

    protected function registerStepRegistry(): void
    {
        $this->app->singleton(function (): CheckoutStepRegistry {
            $registry = new CheckoutStepRegistry;

            $enabledSteps = config('checkout.steps.enabled', []);
            foreach ($enabledSteps as $step => $enabled) {
                if (! $enabled) {
                    $registry->disable($step);
                }
            }

            $order = config('checkout.steps.order', []);

            if (! empty($order)) {
                $registry->setOrder($order);
            }

            return $registry;
        });

        $this->app->alias(CheckoutStepRegistry::class, CheckoutStepRegistryInterface::class);
        $this->app->alias(CheckoutStepRegistry::class, 'checkout.steps');
    }

    protected function registerPaymentGatewayResolver(): void
    {
        $this->app->singleton(function (): PaymentGatewayResolver {
            $resolver = new PaymentGatewayResolver;

            $this->registerBuiltInPaymentProcessors($resolver);

            return $resolver;
        });

        $this->app->alias(PaymentGatewayResolver::class, PaymentGatewayResolverInterface::class);
        $this->app->alias(PaymentGatewayResolver::class, 'checkout.payment');
    }

    protected function registerCheckoutService(): void
    {
        $this->app->singleton(CheckoutService::class, fn ($app) => new CheckoutService(
            stepRegistry: $app->make(CheckoutStepRegistryInterface::class),
            events: $app->make(Dispatcher::class),
            stepExecutor: $app->make(StepExecutor::class),
            finalizer: $app->make(CheckoutFinalizer::class),
            paymentResolver: $app->make(PaymentGatewayResolverInterface::class),
            attemptManager: $app->make(PaymentAttemptManager::class),
            processGuard: $app->make(CheckoutProcessGuard::class),
            transformerResolver: $app->make(SessionDataTransformerResolver::class),
            cartManager: $app->bound(CartManagerInterface::class) ? $app->make(CartManagerInterface::class) : null,
        ));

        $this->app->alias(CheckoutService::class, CheckoutServiceInterface::class);
        $this->app->alias(CheckoutService::class, 'checkout');

        $this->app->scoped(CheckoutProcessGuard::class, fn (): CheckoutProcessGuard => new CheckoutProcessGuard);
        $this->app->scoped(CheckoutDiscountCommitmentBuffer::class, fn (): CheckoutDiscountCommitmentBuffer => new CheckoutDiscountCommitmentBuffer);
    }

    protected function registerDefaultSteps(): void
    {
        $registry = $this->app->make(CheckoutStepRegistry::class);

        $registry->registerLazy('validate_cart', fn () => $this->app->make(ValidateCartStep::class));
        $registry->registerLazy('resolve_customer', fn () => $this->app->make(ResolveCustomerStep::class));
        $registry->registerLazy('calculate_pricing', fn () => $this->app->make(CalculatePricingStep::class));
        $registry->registerLazy('calculate_shipping', fn () => $this->app->make(CalculateShippingStep::class));
        $registry->registerLazy('process_payment', fn () => $this->app->make(ProcessPaymentStep::class));
        $registry->registerLazy('persist_customer', fn () => $this->app->make(PersistCustomerStep::class));
        $registry->registerLazy('create_order', fn () => $this->app->make(CreateOrderStep::class));
        $registry->registerLazy('dispatch_documents', fn () => $this->app->make(DispatchDocumentGenerationStep::class));
    }

    protected function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app->make('events')->listen(RequestReceived::class, function (): void {
            $this->app->make(CheckoutProcessGuard::class)->flushState();
        });

        if (class_exists(RequestTerminated::class)) {
            $this->app->make('events')->listen(RequestTerminated::class, function (): void {
                $this->app->make(CheckoutProcessGuard::class)->flushState();
            });
        }
    }

    protected function registerOptionalIntegrations(): void
    {
        $registry = $this->app->make(CheckoutStepRegistry::class);

        $this->registerOptionalSteps($registry);

        $this->registerChipIntegration();
        $this->registerVoucherIntegration();

        $order = $registry->getOrder();

        if (! empty($order)) {
            $normalizedOrder = app(CheckoutStepOrderPolicy::class)->normalizeInventoryStepOrder($registry, $order);
            $registry->setOrder($normalizedOrder);
        }
    }

    protected function validateOwnerConfiguration(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('checkout.owner')->enabled) {
            return;
        }

        if (! $this->app->bound(OwnerResolverInterface::class)) {
            throw new RuntimeException(
                'Checkout owner is enabled but no resolver is bound. ' .
                'Bind ' . OwnerResolverInterface::class . ' (recommended via COMMERCE_OWNER_RESOLVER / commerce-support config).'
            );
        }
    }

    protected function configureSpatieWebhookClient(): void
    {
        if (! class_exists(WebhookCall::class)) {
            return;
        }

        $configs = config('webhook-client.configs', []);

        if (! is_array($configs)) {
            $configs = [];
        }

        $webhookDefinitions = $this->app->bound(CheckoutWebhookRegistry::class)
            ? $this->app->make(CheckoutWebhookRegistry::class)->definitions()
            : $this->configuredWebhookDefinitions();

        $checkoutConfigNames = ['checkout.webhook'];

        foreach ($webhookDefinitions as $definition) {
            $checkoutConfigNames[] = $definition['config'];
        }

        $configs = array_values(array_filter($configs, static function (mixed $existingConfig) use ($checkoutConfigNames): bool {
            if (! is_array($existingConfig)) {
                return false;
            }

            if (in_array($existingConfig['name'] ?? null, $checkoutConfigNames, true)) {
                return false;
            }

            $processWebhookJob = $existingConfig['process_webhook_job'] ?? null;

            return is_string($processWebhookJob) && $processWebhookJob !== '';
        }));

        foreach ($webhookDefinitions as $definition) {
            $headers = $definition['headers'] !== []
                ? $definition['headers']
                : ['x-signature', 'stripe-signature'];

            $configs[] = [
                'name' => $definition['config'],
                'signing_secret' => '',
                'signature_header_name' => $headers[0],
                'signature_validator' => EntryPoints\Webhooks\CheckoutSpatieSignatureValidator::class,
                'webhook_profile' => EntryPoints\Webhooks\CheckoutWebhookProfile::class,
                'webhook_response' => EntryPoints\Webhooks\CheckoutWebhookResponse::class,
                'webhook_model' => WebhookCall::class,
                'store_headers' => $headers,
                'process_webhook_job' => EntryPoints\Webhooks\ProcessCheckoutWebhook::class,
            ];
        }

        config([
            'webhook-client.configs' => $configs,
        ]);

        $this->app->forgetInstance(WebhookConfigRepository::class);
    }

    /**
     * @return array<string, array{path: string, config: string, gateways: array<int, string>, headers: array<int, string>}>
     */
    private function configuredWebhookDefinitions(): array
    {
        $configured = config('checkout.routes.webhooks', []);

        if (! is_array($configured)) {
            return [];
        }

        $definitions = [];

        foreach ($configured as $key => $webhook) {
            if (! is_string($key) || $key === '' || ! is_array($webhook)) {
                continue;
            }

            $path = $webhook['path'] ?? null;
            $configName = $webhook['config'] ?? null;

            if (! is_string($path) || $path === '' || ! is_string($configName) || $configName === '') {
                continue;
            }

            $gateways = is_array($webhook['gateways'] ?? null)
                ? array_values(array_filter($webhook['gateways'], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : [$key];
            $headers = is_array($webhook['headers'] ?? null)
                ? array_values(array_filter($webhook['headers'], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                : ($key === 'stripe' ? ['stripe-signature'] : ['x-signature']);

            $definitions[$key] = [
                'path' => $path,
                'config' => $configName,
                'gateways' => $gateways,
                'headers' => $headers,
            ];
        }

        return $definitions;
    }

    protected function registerSpatieWebhookClient(): void
    {
        if (! class_exists(WebhookClientServiceProvider::class)) {
            return;
        }

        if (method_exists($this->app, 'getProvider') && $this->app->getProvider(WebhookClientServiceProvider::class) instanceof WebhookClientServiceProvider) {
            return;
        }

        $this->app->register(WebhookClientServiceProvider::class);
    }

    protected function validatePaymentGatewayConfiguration(?PaymentGatewayResolver $resolver = null): void
    {
        $stepEnabled = config('checkout.steps.enabled.process_payment', true);

        if (! $stepEnabled) {
            return;
        }

        $resolver ??= $this->app->make(PaymentGatewayResolver::class);

        if ($resolver->getAvailable() === []) {
            throw MissingPaymentGatewayException::noGatewayInstalled();
        }

        if (app()->environment('production')) {
            if (! (bool) config('checkout.webhooks.verify_signature', true)) {
                throw new RuntimeException('Checkout webhook signature verification must be enabled in production.');
            }

            foreach ($resolver->getAvailable() as $processor) {
                if (! $processor instanceof WebhookCapablePaymentProcessorInterface) {
                    continue;
                }

                $handler = $processor->getWebhookHandler();

                if ($handler instanceof ValidatesWebhookConfiguration) {
                    $handler->validateWebhookConfiguration();
                }
            }
        }
    }

    protected function validateCallbackTokenConfiguration(): void
    {
        $ttl = (int) config('checkout.payment.callback_token_ttl', 0);
        $maxAttempts = (int) config('checkout.payment.callback_rate_limit.max_attempts', 0);
        $decaySeconds = (int) config('checkout.payment.callback_rate_limit.decay_seconds', 0);

        if ($ttl < 1 || $ttl > 60 * 60 * 24) {
            throw new RuntimeException('Checkout callback token TTL must be between 1 second and 24 hours.');
        }

        if ($maxAttempts < 1 || $decaySeconds < 1) {
            throw new RuntimeException('Checkout callback rate limiting must define positive attempts and decay values.');
        }
    }

    protected function registerChipIntegration(): void
    {
        $registrar = new ChipIntegrationRegistrar;
        $registrar->register();
    }

    protected function registerVoucherIntegration(): void
    {
        if (! class_exists(VoucherServiceProvider::class)) {
            return;
        }

        $this->app->make(Dispatcher::class)
            ->listen(CheckoutCompleted::class, RedeemVouchersOnCheckoutCompleted::class);
    }

    protected function freezeStepRegistry(): void
    {
        $registry = $this->app->make(CheckoutStepRegistry::class);

        foreach ($this->app->tagged('checkout.steps') as $contributor) {
            if ($contributor instanceof StepContributor) {
                foreach ($contributor->steps() as $identifier => $factory) {
                    $registry->registerLazy($identifier, $factory);
                }
            }
        }

        $registry->freeze();
    }

    private function registerBuiltInPaymentProcessors(PaymentGatewayResolver $resolver): void
    {
        $gateways = (array) config('checkout.payment.gateways', []);

        if (class_exists(GatewayManager::class) && ($gateways['cashier']['enabled'] ?? true)) {
            $resolver->register('cashier', app(CashierProcessor::class));
        }

        if (class_exists(Cashier::class) && ($gateways['cashier-chip']['enabled'] ?? true)) {
            $resolver->register('cashier-chip', app(CashierChipProcessor::class));
        }

        if (class_exists(Chip::class) && ($gateways['chip']['enabled'] ?? true)) {
            $resolver->register('chip', app(ChipProcessor::class));
        }
    }

    private function registerOptionalSteps(MutableStepRegistryInterface $registry): void
    {
        $this->registerInventoryStep($registry);
        $this->registerScopedCapacitySteps($registry);
        $this->registerTaxStep($registry);
        $this->registerDiscountStep($registry);
    }

    private function registerInventoryStep(MutableStepRegistryInterface $registry): void
    {
        if ($this->hasInventoryPackage() && config('checkout.integrations.inventory.enabled', true)) {
            $this->app->singleton(CheckoutInventory::class, InventoryAdapter::class);
            $this->app->alias(CheckoutInventory::class, InventoryCompensationInterface::class);
            $registry->registerLazy('reserve_inventory', fn () => new ReserveInventoryStep(
                inventoryAdapter: app(CheckoutInventory::class),
                stepRegistry: app(CheckoutStepRegistryInterface::class),
            ));
        } else {
            $registry->disable('reserve_inventory');
        }
    }

    private function registerScopedCapacitySteps(MutableStepRegistryInterface $registry): void
    {
        if (! $this->hasInventoryPackage() || ! app()->bound(ScopedCapacityCheckoutProviderInterface::class)) {
            $registry->disable('reserve_scoped_capacity');
            $registry->disable('commit_scoped_capacity');

            return;
        }

        $registry->registerLazy('reserve_scoped_capacity', fn () => app(ReserveScopedCapacityStep::class));
        $registry->registerLazy('commit_scoped_capacity', fn () => app(CommitScopedCapacityStep::class));
    }

    private function registerTaxStep(MutableStepRegistryInterface $registry): void
    {
        if ($this->hasTaxPackage() && config('checkout.integrations.tax.enabled', true)) {
            $registry->registerLazy('calculate_tax', fn () => new CalculateTaxStep(
                taxAdapter: app(CheckoutTaxProvider::class),
            ));
        } else {
            $registry->disable('calculate_tax');
        }
    }

    private function registerDiscountStep(MutableStepRegistryInterface $registry): void
    {
        if ($this->hasDiscountPackages() && $this->isDiscountsEnabled()) {
            $registry->registerLazy('apply_discounts', fn () => new ApplyDiscountsStep(
                promotionsAdapter: app(PromotionsAdapter::class),
                vouchersAdapter: app(VouchersAdapter::class),
            ));
        } else {
            $registry->disable('apply_discounts');
        }
    }

    private function hasInventoryPackage(): bool
    {
        return class_exists(InventoryServiceProvider::class);
    }

    private function hasTaxPackage(): bool
    {
        return class_exists(TaxServiceProvider::class);
    }

    private function hasDiscountPackages(): bool
    {
        return class_exists(PromotionsServiceProvider::class)
            || class_exists(VoucherServiceProvider::class);
    }

    private function isDiscountsEnabled(): bool
    {
        return config('checkout.integrations.promotions.enabled', true)
            || config('checkout.integrations.vouchers.enabled', true);
    }
}
