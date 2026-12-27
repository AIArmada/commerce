<?php

declare(strict_types=1);

namespace AIArmada\Cart;

use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Conditions\Handlers\ConditionTypeHandlerRegistry;
use AIArmada\Cart\Conditions\PercentageRate;
use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Models\CartCheckoutLineItem;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipeline;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineContext;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineFactory;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineResult;
use AIArmada\Cart\Services\CartConditionResolver;
use AIArmada\Cart\Services\CartFactory;
use AIArmada\Cart\Storage\StorageInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Cart\Traits\CalculatesTotals;
use AIArmada\Cart\Traits\DispatchesEvents;
use AIArmada\Cart\Traits\HasLazyPipeline;
use AIArmada\Cart\Traits\ManagesBuyables;
use AIArmada\Cart\Traits\ManagesConditions;
use AIArmada\Cart\Traits\ManagesDynamicConditions;
use AIArmada\Cart\Traits\ManagesInstances;
use AIArmada\Cart\Traits\ManagesItems;
use AIArmada\Cart\Traits\ManagesMetadata;
use AIArmada\Cart\Traits\ManagesStorage;
use AIArmada\CommerceSupport\Contracts\Payment\CheckoutableInterface;
use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

final class Cart implements CheckoutableInterface
{
    use CalculatesTotals;
    use DispatchesEvents;
    use HasLazyPipeline;
    use ManagesBuyables;
    use ManagesConditions;
    use ManagesDynamicConditions;
    use ManagesInstances;
    use ManagesItems;
    use ManagesMetadata;
    use ManagesStorage;

    private CartConditionResolver $conditionResolver;

    private ?ConditionProviderRegistry $conditionProviderRegistry = null;

    private bool $syncingConditionProviders = false;

    private int $conditionProviderSyncGeneration = 0;

    private ?CartFactory $cartFactory = null;

    private ?ConditionPipelineFactory $pipelineFactory = null;

    private ?ConditionTypeHandlerRegistry $conditionTypeHandlerRegistry = null;

    public function __construct(
        private StorageInterface $storage,
        private string $identifier,
        private ?Dispatcher $events = null,
        private string $instanceName = 'default',
        private bool $eventsEnabled = true,
        ?CartConditionResolver $conditionResolver = null,
        ?ConditionProviderRegistry $conditionProviderRegistry = null,
        ?CartFactory $cartFactory = null,
        ?ConditionPipelineFactory $pipelineFactory = null,
        ?ConditionTypeHandlerRegistry $conditionTypeHandlerRegistry = null,
    ) {
        $this->conditionResolver = $conditionResolver
            ?? (function_exists('app') ? app(CartConditionResolver::class) : new CartConditionResolver);

        if ($conditionProviderRegistry !== null) {
            $this->conditionProviderRegistry = $conditionProviderRegistry;
        } elseif (function_exists('app') && app()->bound(ConditionProviderRegistry::class)) {
            $this->conditionProviderRegistry = app(ConditionProviderRegistry::class);
        }

        if ($cartFactory !== null) {
            $this->cartFactory = $cartFactory;
        }

        if ($pipelineFactory !== null) {
            $this->pipelineFactory = $pipelineFactory;
        }

        if ($conditionTypeHandlerRegistry !== null) {
            $this->conditionTypeHandlerRegistry = $conditionTypeHandlerRegistry;
            $this->setConditionTypeHandlerRegistry($conditionTypeHandlerRegistry);
        } elseif (function_exists('app') && app()->bound(ConditionTypeHandlerRegistry::class)) {
            $this->conditionTypeHandlerRegistry = app(ConditionTypeHandlerRegistry::class);
            $this->setConditionTypeHandlerRegistry($this->conditionTypeHandlerRegistry);
        }
    }

    /**
     * Get the cart identifier.
     */
    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /**
     * Set the cart identifier.
     *
     * This creates a new cart instance with the specified identifier.
     * Useful for switching between different user/session carts at runtime.
     */
    public function setIdentifier(string $identifier): static
    {
        if ($this->identifier === $identifier) {
            return $this;
        }

        if ($this->cartFactory !== null) {
            return $this->cartFactory->cloneForIdentifier($this, $identifier);
        }

        return new static(
            $this->storage,
            $identifier,
            $this->events,
            $this->instanceName,
            $this->eventsEnabled,
            $this->conditionResolver,
            $this->conditionProviderRegistry,
            $this->cartFactory,
            $this->pipelineFactory,
            $this->conditionTypeHandlerRegistry,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $serializedStorage = null;

        try {
            $serializedStorage = serialize($this->storage);
        } catch (Throwable) {
        }

        return [
            'identifier' => $this->identifier,
            'instanceName' => $this->instanceName,
            'eventsEnabled' => $this->eventsEnabled,
            'ownerType' => $this->storage->getOwnerType(),
            'ownerId' => $this->storage->getOwnerId(),
            'storage' => $serializedStorage,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->identifier = (string) $data['identifier'];
        $this->instanceName = (string) ($data['instanceName'] ?? 'default');
        $this->eventsEnabled = (bool) ($data['eventsEnabled'] ?? true);

        $storageData = $data['storage'] ?? null;
        $storage = is_string($storageData) ? unserialize($storageData) : null;

        $this->storage = $storage instanceof StorageInterface
            ? $storage
            : $this->resolveUnserializedStorage($data);

        $this->events = function_exists('app') && app()->bound(Dispatcher::class)
            ? app(Dispatcher::class)
            : null;
        $this->conditionResolver = function_exists('app') && app()->bound(CartConditionResolver::class)
            ? app(CartConditionResolver::class)
            : new CartConditionResolver;
        $this->conditionProviderRegistry = function_exists('app') && app()->bound(ConditionProviderRegistry::class)
            ? app(ConditionProviderRegistry::class)
            : null;
        $this->cartFactory = function_exists('app') && app()->bound(CartFactory::class)
            ? app(CartFactory::class)
            : null;
        $this->pipelineFactory = function_exists('app') && app()->bound(ConditionPipelineFactory::class)
            ? app(ConditionPipelineFactory::class)
            : null;
        $this->conditionTypeHandlerRegistry = function_exists('app') && app()->bound(ConditionTypeHandlerRegistry::class)
            ? app(ConditionTypeHandlerRegistry::class)
            : null;

        if ($this->conditionTypeHandlerRegistry !== null) {
            $this->setConditionTypeHandlerRegistry($this->conditionTypeHandlerRegistry);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveUnserializedStorage(array $data): StorageInterface
    {
        if (! function_exists('app') || ! app()->bound(StorageInterface::class)) {
            return new InMemoryStorage;
        }

        $ownerType = is_string($data['ownerType'] ?? null) ? $data['ownerType'] : null;
        $ownerId = $data['ownerId'] ?? null;
        $ownerId = is_string($ownerId) || is_int($ownerId) ? $ownerId : null;
        $owner = OwnerContext::fromTypeAndId($ownerType, $ownerId);

        $storage = OwnerContext::withOwner(
            $owner,
            static fn (): StorageInterface => app(StorageInterface::class),
        );

        if ($owner !== null) {
            if ($storage->getOwnerType() !== $ownerType || (string) $storage->getOwnerId() !== (string) $ownerId) {
                $storage = $storage->withOwner($owner);
            }
        } elseif ($storage->getOwnerType() !== null || $storage->getOwnerId() !== null) {
            $storage = $storage->withOwner(null);
        }

        return $storage;
    }

    /**
     * Line items for checkout. Each wrapper reports its pre-condition unit
     * price and exact line discount so unit_price * quantity - discount
     * reconciles with the line subtotal; cart-level adjustments surface on
     * the cart's discount and tax terms.
     *
     * @return iterable<CartCheckoutLineItem>
     */
    public function getCheckoutLineItems(): iterable
    {
        return $this->getItems()->map(
            fn (CartItem $item): CartCheckoutLineItem => new CartCheckoutLineItem($item)
        );
    }

    public function getCheckoutCurrency(): string
    {
        return $this->currency();
    }

    private function checkoutMoney(int $amount): Money
    {
        return new Money($amount, new Currency($this->currency()), false);
    }

    /**
     * Exact subtotal over the yielded line items, including rounding remainders.
     */
    public function getCheckoutSubtotal(): Money
    {
        return $this->checkoutMoney($this->checkoutSubtotalMinor());
    }

    /**
     * Net cart-level price reduction. Non-negative by construction; net
     * surcharges surface on the tax term instead.
     */
    public function getCheckoutDiscount(): Money
    {
        return $this->checkoutMoney(max(0, $this->checkoutSubtotalMinor() - $this->checkoutTotalMinor()));
    }

    /**
     * Net cart-level surcharge above the line-item subtotal, plus any
     * attribute-declared line taxes the gateway applies on top of the
     * condition-adjusted total. The cart prices adjustments through
     * conditions, so the first term is the positive part of the net
     * adjustment rather than a separately computed tax figure.
     */
    public function getCheckoutTax(): Money
    {
        return $this->checkoutMoney(max(0, $this->checkoutTotalMinor() - $this->checkoutSubtotalMinor()) + $this->checkoutAttributeTaxMinor());
    }

    /**
     * Condition-adjusted total plus attribute-declared line taxes, matching
     * what the gateway charges for the yielded line items.
     */
    public function getCheckoutTotal(): Money
    {
        return $this->checkoutMoney($this->checkoutTotalMinor() + $this->checkoutAttributeTaxMinor());
    }

    public function getCheckoutReference(): string
    {
        if ($this->getId() !== null) {
            return $this->getId();
        }

        return self::escapeReferencePart($this->getIdentifier()) . ':' . self::escapeReferencePart($this->getInstanceName());
    }

    private static function escapeReferencePart(string $part): string
    {
        return str_replace(['%', ':'], ['%25', '%3A'], $part);
    }

    public function getCheckoutNotes(): ?string
    {
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCheckoutMetadata(): array
    {
        return array_merge(
            $this->getAllMetadata(),
            ['identifier' => $this->getIdentifier(), 'instance' => $this->getInstanceName()]
        );
    }

    private function checkoutSubtotalMinor(): int
    {
        $minor = 0;

        foreach ($this->getCheckoutLineItems() as $item) {
            $minor += (int) $item->getLineItemPrice()->getAmount() * $item->getLineItemQuantity();
        }

        return $minor;
    }

    private function checkoutTotalMinor(): int
    {
        return max(0, (int) $this->total()->getAmount());
    }

    /**
     * Attribute-declared line taxes the gateway applies. Uses each checkout
     * line's gateway-facing rate, so lines with a tax condition (already
     * baked into the price and reported as 0.0) contribute nothing. The
     * declared rate is mirrored verbatim per line, half-up.
     */
    private function checkoutAttributeTaxMinor(): int
    {
        $minor = 0;

        foreach ($this->getCheckoutLineItems() as $item) {
            $percent = $item->getLineItemTaxPercent();

            if ($percent === 0.0) {
                continue;
            }

            $lineMinor = (int) $item->getLineItemSubtotal()->getAmount();
            $minor += PercentageRate::fromDecimal($percent / 100)->calculateAdjustment($lineMinor);
        }

        return $minor;
    }

    public function getConditionResolver(): CartConditionResolver
    {
        return $this->conditionResolver;
    }

    public function getConditionProviderRegistry(): ?ConditionProviderRegistry
    {
        return $this->conditionProviderRegistry;
    }

    public function getEvents(): ?Dispatcher
    {
        return $this->events;
    }

    public function isEventsEnabled(): bool
    {
        return $this->eventsEnabled;
    }

    /**
     * Get stored cart conditions without syncing providers.
     */
    public function getStoredConditions(): CartConditionCollection
    {
        return $this->getConditionsFromStorage();
    }

    /**
     * Sync registered condition providers with stored cart conditions.
     */
    public function syncConditionProviders(): void
    {
        if ($this->syncingConditionProviders) {
            return;
        }

        $this->conditionProviderSyncGeneration++;
        $this->syncingConditionProviders = true;

        try {
            $this->applyConditionProviders();
        } finally {
            $this->syncingConditionProviders = false;
        }
    }

    public function isSyncingConditionProviders(): bool
    {
        return $this->syncingConditionProviders;
    }

    public function getConditionProviderSyncGeneration(): int
    {
        return $this->conditionProviderSyncGeneration;
    }

    private function applyConditionProviders(): void
    {
        $registry = $this->getConditionProviderRegistry();

        if ($registry === null) {
            return;
        }

        $providers = $registry->all();

        if ($providers === []) {
            return;
        }

        $providerKeys = $registry->providerKeys();

        $mutated = $this->mutateConditions(function (CartConditionCollection $conditions) use ($providers, $providerKeys): ?CartConditionCollection {
            $original = $conditions->toArray();

            foreach ($conditions as $condition) {
                $providerKey = $condition->getAttribute('__provider');

                if (is_string($providerKey) && $providerKey !== '' && ! in_array($providerKey, $providerKeys, true)) {
                    $conditions->forget($condition->getName());
                }
            }

            foreach ($providers as $provider) {
                $providerKey = $provider::class;

                foreach ($conditions as $condition) {
                    if ($condition->getAttribute('__provider') !== $providerKey) {
                        continue;
                    }

                    if (! $provider->validate($condition, $this)) {
                        $conditions->forget($condition->getName());
                    }
                }

                foreach ($provider->getConditionsFor($this) as $condition) {
                    if (! $provider->validate($condition, $this)) {
                        continue;
                    }

                    $condition = $this->withProviderAttribute($condition, $providerKey);
                    $conditions->put($condition->getName(), $condition);
                }
            }

            if (CanonicalJson::normalize($conditions->toArray()) === CanonicalJson::normalize($original)) {
                return null;
            }

            return $conditions;
        });

        if ($mutated) {
            $this->conditionStorageChanged();
        }
    }

    private function withProviderAttribute(CartCondition $condition, string $providerKey): CartCondition
    {
        if ($condition->getAttribute('__provider') === $providerKey) {
            return $condition;
        }

        $attributes = $condition->getAttributes();
        $attributes['__provider'] = $providerKey;

        return new CartCondition(
            name: $condition->getName(),
            type: $condition->getType(),
            target: $condition->getTargetDefinition(),
            value: $condition->getValue(),
            attributes: $attributes,
            order: $condition->getOrder(),
            rules: $condition->getRules(),
            maxDiscount: $condition->getMaxDiscount(),
        );
    }

    /**
     * Evaluate the condition pipeline for the current cart state.
     *
     * @param  callable(ConditionPipeline):void|null  $configure  Optional pipeline configuration callback
     */
    public function evaluateConditionPipeline(
        ?callable $configure = null,
        ?CartConditionCollection $conditions = null,
        ?int $initialAmount = null,
        ?CartCollection $items = null,
    ): ConditionPipelineResult {
        $pipeline = $this->pipelineFactory?->createEager() ?? new ConditionPipeline;

        if ($configure !== null) {
            $configure($pipeline);
        }

        return $pipeline->process(new ConditionPipelineContext($this, $conditions, $initialAmount, $items));
    }

    /**
     * Initialize cart with rules factory for dynamic condition persistence.
     *
     * This method sets up the rules factory and automatically restores
     * any previously persisted dynamic conditions.
     *
     * @param  RulesFactoryInterface<Cart, CartItem>  $factory  Factory to create rule closures
     */
    public function withRulesFactory(RulesFactoryInterface $factory): static
    {
        $this->setRulesFactory($factory);
        $this->restoreDynamicConditions();

        return $this;
    }

    /**
     * Get cart version for change tracking
     * Useful for detecting cart modifications and optimistic locking
     *
     * @return int|null Version number or null if not supported by storage driver
     */
    public function getVersion(): ?int
    {
        return $this->storage->getVersion($this->getIdentifier(), $this->instance());
    }

    /**
     * Get cart ID (primary key) from storage
     * Useful for linking carts to external systems like payment gateways, orders, etc.
     *
     * @return string|null Cart UUID or null if not supported by storage driver
     */
    public function getId(): ?string
    {
        return $this->storage->getId($this->getIdentifier(), $this->instance());
    }

    /**
     * Get cart creation timestamp
     * Returns when the cart was first created in storage.
     *
     * @return string|null ISO 8601 timestamp or null if not supported
     */
    public function getCreatedAt(): ?string
    {
        return $this->storage->getCreatedAt($this->getIdentifier(), $this->instance());
    }

    /**
     * Get cart last updated timestamp
     * Returns when the cart was last modified.
     *
     * @return string|null ISO 8601 timestamp or null if not supported
     */
    public function getUpdatedAt(): ?string
    {
        return $this->storage->getUpdatedAt($this->getIdentifier(), $this->instance());
    }
}
