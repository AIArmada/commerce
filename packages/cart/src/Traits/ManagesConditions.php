<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Handlers\ConditionTypeHandlerInterface;
use AIArmada\Cart\Conditions\Handlers\ConditionTypeHandlerRegistry;
use AIArmada\Cart\Conditions\Target;
use AIArmada\Cart\Events\CartConditionAdded;
use AIArmada\Cart\Events\CartConditionRemoved;
use AIArmada\Cart\Events\ItemConditionAdded;
use AIArmada\Cart\Events\ItemConditionRemoved;
use AIArmada\Cart\Exceptions\InvalidCartConditionException;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\CartConditionConvertible;
use Closure;
use Traversable;

trait ManagesConditions
{
    private ?ConditionTypeHandlerRegistry $conditionTypeHandlerRegistry = null;

    private function conditionStorageChanged(): void
    {
        if ($this->evaluatingDynamicConditions) {
            $this->invalidatePipelineCache();

            return;
        }

        $this->markDynamicConditionsDirty();
    }

    public function setConditionTypeHandlerRegistry(ConditionTypeHandlerRegistry $registry): void
    {
        $this->conditionTypeHandlerRegistry = $registry;
    }

    private function getHandlerForType(string $type): ?ConditionTypeHandlerInterface
    {
        return $this->conditionTypeHandlerRegistry?->has($type)
            ? $this->conditionTypeHandlerRegistry->get($type)
            : null;
    }

    /**
     * Add condition to cart
     *
     * @param  mixed  $condition  Condition instance, array definition, or iterable list of conditions
     *
     * @throws InvalidCartConditionException If attempting to add a dynamic condition (with rules) or conversion fails
     */
    public function addCondition(mixed $condition): static
    {
        foreach ($this->normalizeConditionInput($condition) as $entry) {
            $cartCondition = $this->resolveToCartCondition($entry);

            if ($cartCondition->isDynamic()) {
                throw new InvalidCartConditionException(
                    sprintf(
                        'Cannot add dynamic condition "%s" using addCondition(). Dynamic conditions (with validation rules) must be registered using registerDynamicCondition() instead. Alternatively, create a static copy using withoutRules() if you want to bypass validation.',
                        $cartCondition->getName()
                    )
                );
            }

            $this->addCartCondition($cartCondition);
        }

        return $this;
    }

    /**
     * Get cart conditions
     */
    public function getConditions(): CartConditionCollection
    {
        $this->syncConditionProviders();

        $this->evaluateDynamicConditionsIfDirty();

        return $this->getConditionsFromStorage();
    }

    /**
     * Get cart conditions directly from storage without triggering dynamic evaluation.
     *
     * This should be used internally during dynamic condition evaluation to prevent
     * infinite recursion. External callers should use getConditions() instead.
     */
    protected function getConditionsFromStorage(): CartConditionCollection
    {
        $conditions = $this->storage->getConditions($this->getIdentifier(), $this->instance());

        $collection = new CartConditionCollection;
        foreach ($conditions as $conditionData) {
            if (isset($conditionData['name'])) {
                $condition = CartCondition::fromArray($conditionData);
                $collection->put($condition->getName(), $condition);
            }
        }

        return $collection;
    }

    /**
     * Get condition by name
     */
    public function getCondition(string $name): mixed
    {
        return $this->getConditions()->get($name);
    }

    /**
     * Remove cart condition by name
     */
    public function removeCondition(string $name): bool
    {
        $removedCondition = null;

        $mutated = $this->mutateConditions(function (CartConditionCollection $conditions) use ($name, &$removedCondition): ?CartConditionCollection {
            if (! $conditions->has($name)) {
                return null;
            }

            $removedCondition = $conditions->get($name);

            $conditions->forget($name);

            return $conditions;
        });

        if (! $mutated) {
            return false;
        }

        $this->conditionStorageChanged();

        if ($removedCondition) {
            $this->dispatchEvent(new CartConditionRemoved($removedCondition, $this));
        }

        return true;
    }

    /**
     * Clear all cart conditions
     */
    public function clearConditions(): bool
    {
        $removed = [];

        $this->mutateConditions(function (CartConditionCollection $conditions) use (&$removed): CartConditionCollection {
            $removed = $conditions->all();

            return new CartConditionCollection;
        });

        $this->conditionStorageChanged();
        $this->dispatchCartConditionRemovals($removed);

        return true;
    }

    /**
     * Get conditions by type
     */
    public function getConditionsByType(string $type): CartConditionCollection
    {
        return $this->getConditions()->filter(fn (CartCondition $condition) => $condition->getType() === $type);
    }

    /**
     * Remove conditions by type
     */
    public function removeConditionsByType(string $type): bool
    {
        $removed = [];

        $mutated = $this->mutateConditions(function (CartConditionCollection $conditions) use ($type, &$removed): ?CartConditionCollection {
            $conditionsToRemove = $conditions->filter(fn (CartCondition $condition) => $condition->getType() === $type);

            if ($conditionsToRemove->isEmpty()) {
                return null;
            }

            $removed = $conditionsToRemove->all();

            foreach ($conditionsToRemove as $condition) {
                $conditions->forget($condition->getName());
            }

            return $conditions;
        });

        if (! $mutated) {
            return false;
        }

        $this->conditionStorageChanged();
        $this->dispatchCartConditionRemovals($removed);

        return true;
    }

    /**
     * Add condition to specific item
     */
    public function addItemCondition(string $itemId, CartCondition $condition): bool
    {
        if ($condition->isDynamic()) {
            throw new InvalidCartConditionException(
                sprintf(
                    'Cannot add dynamic condition "%s" to an item using addItemCondition(). Register item-scoped dynamic conditions at cart scope with registerDynamicCondition() instead.',
                    $condition->getName()
                )
            );
        }

        $baseValue = null;

        $mutated = $this->mutateItems(function (CartCollection $cartItems) use ($itemId, $condition, &$baseValue): ?CartCollection {
            $baseValue = null;

            if (! $cartItems->has($itemId)) {
                return null;
            }

            $item = $cartItems->get($itemId);
            assert($item !== null, 'Item should exist since we checked has()');
            $baseValue = $item->getRawSubtotal();
            $cartItems->put($itemId, $item->addCondition($condition));

            return $cartItems;
        });

        if (! $mutated) {
            return false;
        }

        $this->conditionStorageChanged();

        $this->dispatchEvent(new ItemConditionAdded($condition, $this, $itemId, $baseValue));

        return true;
    }

    /**
     * Remove condition from specific item
     */
    public function removeItemCondition(string $itemId, string $conditionName): bool
    {
        $removedCondition = null;

        $mutated = $this->mutateItems(function (CartCollection $cartItems) use ($itemId, $conditionName, &$removedCondition): ?CartCollection {
            if (! $cartItems->has($itemId)) {
                return null;
            }

            $item = $cartItems->get($itemId);
            assert($item !== null, 'Item should exist since we checked has()');

            if (! $item->conditions->has($conditionName)) {
                return null;
            }

            $removedCondition = $item->conditions->get($conditionName);
            $cartItems->put($itemId, $item->removeCondition($conditionName));

            return $cartItems;
        });

        if (! $mutated) {
            return false;
        }

        $this->conditionStorageChanged();

        if ($removedCondition) {
            $this->dispatchEvent(new ItemConditionRemoved($removedCondition, $this, $itemId));
        }

        return true;
    }

    /**
     * Remove several item conditions in one cart mutation.
     *
     * @param  array<string, array<string, string|null>>  $expectedConditionIds  item id => condition name => expected condition id
     */
    public function removeItemConditions(array $expectedConditionIds): bool
    {
        if ($expectedConditionIds === []) {
            return false;
        }

        $removed = $this->removeMatchingItemConditions(static function (CartItem $item, CartCondition $condition) use ($expectedConditionIds): bool {
            $expected = $expectedConditionIds[$item->id] ?? [];
            $name = $condition->getName();

            return array_key_exists($name, $expected)
                && $expected[$name] === $condition->getAttribute('condition_id');
        });
        $this->dispatchItemConditionRemovals($removed);

        return $removed !== [];
    }

    /**
     * @param  Closure(CartItem, CartCondition): bool  $matches
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $mutateMetadata
     * @return list<array{string, CartCondition}>
     */
    private function removeMatchingItemConditions(Closure $matches, ?Closure $mutateMetadata = null): array
    {
        $removed = [];
        $mutated = $this->mutateItems(function (CartCollection $items) use ($matches, &$removed): ?CartCollection {
            $removed = [];

            foreach ($items as $item) {
                $updated = $item;

                foreach ($item->conditions as $condition) {
                    if ($matches($item, $condition)) {
                        $removed[] = [$item->id, $condition];
                        $updated = $updated->removeCondition($condition->getName());
                    }
                }

                if ($updated !== $item) {
                    $items->put($item->id, $updated);
                }
            }

            return $removed === [] ? null : $items;
        }, evaluateDynamicConditions: false, mutateMetadata: $mutateMetadata);

        if ($mutated === null) {
            return [];
        }

        $this->conditionStorageChanged();

        return $removed;
    }

    /** @param list<array{string, CartCondition}> $removed */
    private function dispatchItemConditionRemovals(array $removed): void
    {
        foreach ($removed as $index => [$itemId, $condition]) {
            $this->dispatchEvent(new ItemConditionRemoved($condition, $this, $itemId, syncSnapshot: $index === 0));
        }
    }

    /**
     * Clear all conditions from specific item
     */
    public function clearItemConditions(string $itemId): bool
    {
        $removed = [];

        $mutated = $this->mutateItems(function (CartCollection $cartItems) use ($itemId, &$removed): ?CartCollection {
            $removed = [];

            if (! $cartItems->has($itemId)) {
                return null;
            }

            $item = $cartItems->get($itemId);
            assert($item !== null, 'Item should exist since we checked has()');
            $removed = $item->conditions->all();
            $cartItems->put($itemId, $item->clearConditions());

            return $cartItems;
        });

        if (! $mutated) {
            return false;
        }

        $this->conditionStorageChanged();

        foreach (array_values($removed) as $index => $condition) {
            $this->dispatchEvent(new ItemConditionRemoved($condition, $this, $itemId, syncSnapshot: $index === 0));
        }

        return true;
    }

    /**
     * Add a simple discount condition (shopping-cart style)
     */
    /**
     * @param  ConditionTarget|string|array<string, mixed>|null  $target
     */
    public function addDiscount(string $name, string $value, ConditionTarget | string | array | null $target = null): static
    {
        if (! str_starts_with($value, '-')) {
            $value = '-' . $value;
        }
        $condition = new CartCondition(
            name: $name,
            type: 'discount',
            target: $this->normalizeConditionTarget($target, Target::cart()->build()),
            value: $value
        );
        $this->addCondition($condition);

        return $this;
    }

    /**
     * Add a simple fee condition (shopping-cart style)
     * Fees are applied to the total (after discounts and taxes)
     */
    /**
     * @param  ConditionTarget|string|array<string, mixed>|null  $target
     */
    public function addFee(string $name, string $value, ConditionTarget | string | array | null $target = null): static
    {
        $condition = new CartCondition(
            name: $name,
            type: 'fee',
            target: $this->normalizeConditionTarget(
                $target,
                Target::cart()->phase(ConditionPhase::GRAND_TOTAL)->applyAggregate()->build()
            ),
            value: $value
        );
        $this->addCondition($condition);

        return $this;
    }

    /**
     * Add a simple tax condition (shopping-cart style)
     */
    /**
     * @param  ConditionTarget|string|array<string, mixed>|null  $target
     */
    public function addTax(string $name, string $value, ConditionTarget | string | array | null $target = null): static
    {
        $condition = new CartCondition(
            name: $name,
            type: 'tax',
            target: $this->normalizeConditionTarget($target, Target::cart()->build()),
            value: $value
        );
        $this->addCondition($condition);

        return $this;
    }

    /**
     * @param  ConditionTarget|string|array<string, mixed>|null  $target
     * @param  array<string, mixed>  $attributes
     */
    public function addShipping(
        string $name,
        string | int | float $value,
        ConditionTarget | string | array | null $target = null,
        string $method = 'standard',
        array $attributes = []
    ): static {
        if (is_string($value) && ! preg_match('/^[+\-*\/%]/', $value)) {
            $value = '+' . $value;
        }

        $shippingAttributes = array_merge($attributes, [
            'method' => $method,
            'description' => $name,
        ]);

        $handler = $this->getHandlerForType('shipping');
        $handler?->beforeAdd($this, $shippingAttributes);

        $condition = new CartCondition(
            name: $name,
            type: 'shipping',
            target: $this->normalizeConditionTarget(
                $target,
                Target::cart()->phase(ConditionPhase::SHIPPING)->applyAggregate()->build()
            ),
            value: $value,
            attributes: $shippingAttributes
        );
        $this->addCondition($condition);

        return $this;
    }

    public function removeShipping(): void
    {
        $handler = $this->getHandlerForType('shipping');

        if ($handler !== null) {
            $handler->remove($this);

            return;
        }

        foreach ($this->getConditions() as $condition) {
            if ($condition->getType() === 'shipping') {
                $this->removeCondition($condition->getName());
            }
        }
    }

    public function getShipping(): ?CartCondition
    {
        $handler = $this->getHandlerForType('shipping');

        if ($handler !== null) {
            return $handler->get($this);
        }

        foreach ($this->getConditions() as $condition) {
            if ($condition->getType() === 'shipping') {
                return $condition;
            }
        }

        return null;
    }

    /**
     * Get the shipping method from the cart condition
     */
    public function getShippingMethod(): ?string
    {
        $shipping = $this->getShipping();

        if ($shipping) {
            $attributes = $shipping->getAttributes();

            return $attributes['method'] ?? null;
        }

        return null;
    }

    /**
     * Get shipping condition value
     */
    public function getShippingValue(): ?float
    {
        $shipping = $this->getShipping();

        if ($shipping) {
            $value = $shipping->getValue();

            if (is_string($value) && preg_match('/^([+\-*\/%])(.+)$/', $value, $matches)) {
                $operator = $matches[1];
                $numericValue = (float) $matches[2];

                return $operator === '-' ? -$numericValue : $numericValue;
            }

            return (float) $value;
        }

        return null;
    }

    /**
     * @param  ConditionTarget|string|array<string, mixed>|null  $target
     * @param  ConditionTarget|string|array<string, mixed>  $fallback
     */
    private function normalizeConditionTarget(
        ConditionTarget | string | array | null $target,
        ConditionTarget | string | array $fallback
    ): ConditionTarget {
        return ConditionTarget::from($target ?? $fallback);
    }

    /**
     * Add a cart condition
     */
    private function addCartCondition(CartCondition $condition): void
    {
        $baseValue = $this->events !== null && $this->areEventsEnabled() ? $this->getRawSubtotal() : null;

        $this->mutateConditions(function (CartConditionCollection $conditions) use ($condition): CartConditionCollection {
            $conditions->put($condition->getName(), $condition);

            return $conditions;
        });

        $this->conditionStorageChanged();

        $this->dispatchEvent(new CartConditionAdded($condition, $this, $baseValue));
    }

    /** @param array<string|int, CartCondition> $removed */
    private function dispatchCartConditionRemovals(array $removed): void
    {
        foreach (array_values($removed) as $index => $condition) {
            $this->dispatchEvent(new CartConditionRemoved($condition, $this, syncSnapshot: $index === 0));
        }
    }

    /**
     * Normalize the incoming condition payload into a flat list of entries.
     *
     * @return array<int, mixed>
     */
    private function normalizeConditionInput(mixed $condition): array
    {
        if ($condition instanceof CartCondition || $condition instanceof CartConditionConvertible) {
            return [$condition];
        }

        if ($condition instanceof Traversable) {
            return iterator_to_array($condition);
        }

        if (is_array($condition)) {
            return array_is_list($condition) ? $condition : [$condition];
        }

        return [$condition];
    }

    private function resolveToCartCondition(mixed $condition): CartCondition
    {
        if ($condition instanceof CartCondition) {
            return $condition;
        }

        if ($condition instanceof CartConditionConvertible) {
            $resolved = $condition->toCartCondition();
        } elseif (is_array($condition) && ! array_is_list($condition)) {
            $resolved = CartCondition::fromArray($this->normalizeConditionData($condition));
        } else {
            $resolved = $this->getConditionResolver()->resolve($condition);
        }

        if (! $resolved instanceof CartCondition) {
            $type = is_object($condition) ? $condition::class : gettype($condition);

            throw new InvalidCartConditionException("Condition of type {$type} cannot be converted to CartCondition");
        }

        return $resolved;
    }

    /**
     * Normalize user-supplied condition arrays to include structured targets.
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeConditionData(array $data): array
    {
        if (! isset($data['target_definition']) && isset($data['target'])) {
            $data['target_definition'] = ConditionTarget::from($data['target']);
        }

        return $data;
    }
}
