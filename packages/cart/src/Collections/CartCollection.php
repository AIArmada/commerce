<?php

declare(strict_types=1);

namespace AIArmada\Cart\Collections;

use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Models\CartItem;
use Illuminate\Support\Collection;

final class CartCollection extends Collection
{
    public function addItem(CartItem $item): static
    {
        return $this->put($item->id, $item);
    }

    public function removeItem(string $id): static
    {
        return $this->forget($id);
    }

    public function getItem(string $id): ?CartItem
    {
        return $this->get($id);
    }

    public function hasItem(string $id): bool
    {
        return $this->has($id);
    }

    public function getTotalQuantity(): int
    {
        return $this->sum('quantity');
    }

    public function subtotal(): mixed
    {
        return $this->getSubtotal();
    }

    public function subtotalWithoutConditions(): mixed
    {
        return $this->getSubtotalWithoutConditions();
    }

    public function total(): mixed
    {
        return $this->subtotal();
    }

    public function totalWithoutConditions(): mixed
    {
        return $this->subtotalWithoutConditions();
    }

    /**
     * Convert collection to array with formatted output
     *
     * @return array<string, mixed>
     */
    public function toFormattedArray(): array
    {
        return [
            'items' => $this->map(fn (CartItem $item) => $item->toArray())->toArray(),
            'total_quantity' => $this->getTotalQuantity(),
            'subtotal' => $this->getSubtotal(),
            'total' => $this->getSubtotal(),
            'total_without_conditions' => $this->getSubtotalWithoutConditions(),
            'count' => $this->count(),
            'is_empty' => $this->isEmpty(),
        ];
    }

    public function filterByCondition(string $conditionName): static
    {
        return $this->filter(fn (CartItem $item) => $item->hasCondition($conditionName));
    }

    public function filterByConditionType(string $type): static
    {
        return $this->filter(function (CartItem $item) use ($type) {
            return $item->getConditions()->contains(fn ($condition) => $condition->getType() === $type);
        });
    }

    /**
     * Filter items by condition target (DSL string or structured definition)
     *
     * @param  ConditionTarget|string|array<string, mixed>  $target
     */
    public function filterByConditionTarget(ConditionTarget | string | array $target): static
    {
        $targetDefinition = ConditionTarget::from($target);
        $dsl = $targetDefinition->toDsl();

        return $this->filter(function (CartItem $item) use ($dsl) {
            return $item->getConditions()->contains(
                fn (CartCondition $condition) => $condition->getTargetDefinition()->toDsl() === $dsl
            );
        });
    }

    public function filterByConditionValue(string | int $value): static
    {
        return $this->filter(function (CartItem $item) use ($value) {
            return $item->getConditions()->contains(fn ($condition) => $condition->getValue() === $value);
        });
    }

    public function filterByAttribute(string $attribute, mixed $value = null): static
    {
        return $this->filter(function (CartItem $item) use ($attribute, $value) {
            if ($value === null) {
                return $item->hasAttribute($attribute);
            }

            return $item->getAttribute($attribute) === $value;
        });
    }

    public function filterByModel(string $modelClass): static
    {
        return $this->filter(fn (CartItem $item) => $item->isAssociatedWith($modelClass));
    }

    public function searchByName(string $query): static
    {
        return $this->filter(fn (CartItem $item) => str_contains(
            mb_strtolower($item->name),
            mb_strtolower($query)
        ));
    }

    public function sortByPrice(string $direction = 'asc'): static
    {
        return $direction === 'desc'
            ? $this->sortByDesc('price')
            : $this->sortBy('price');
    }

    public function sortByQuantity(string $direction = 'asc'): static
    {
        return $direction === 'desc'
            ? $this->sortByDesc('quantity')
            : $this->sortBy('quantity');
    }

    public function sortByName(string $direction = 'asc'): static
    {
        return $direction === 'desc'
            ? $this->sortByDesc('name')
            : $this->sortBy('name');
    }

    public function uniqueBy(string $property): static
    {
        return $this->unique($property);
    }

    /**
     * Group items by a specific property
     *
     * @return Collection<string, static>
     */
    public function groupByProperty(string $property): Collection
    {
        return $this->groupBy($property);
    }

    public function whereQuantityGreaterThan(int $quantity): static
    {
        return $this->filter(fn (CartItem $item) => $item->quantity > $quantity);
    }

    public function whereQuantityLessThan(int $quantity): static
    {
        return $this->filter(fn (CartItem $item) => $item->quantity < $quantity);
    }

    public function wherePriceBetween(int $min, int $max): static
    {
        return $this->filter(fn (CartItem $item) => $item->price >= $min && $item->price <= $max);
    }

    public function hasItemsWithConditions(): bool
    {
        return $this->contains(fn (CartItem $item) => $item->hasConditions());
    }

    public function getTotalDiscount(): int
    {
        return (int) $this->sum(function (CartItem $item) {
            $discount = $item->getDiscountAmount();

            return $discount->getAmount();
        });
    }

    /**
     * Get statistics about the cart
     *
     * @return array<string, mixed>
     */
    public function getStatistics(): array
    {
        return [
            'total_items' => $this->count(),
            'total_quantity' => $this->getTotalQuantity(),
            'average_price' => (float) ($this->avg('price') ?? 0),
            'highest_price' => (int) ($this->max('price') ?? 0),
            'lowest_price' => (int) ($this->min('price') ?? 0),
            'total_value' => $this->getSubtotal(),
            'total_with_conditions' => $this->getSubtotal(),
            'items_with_conditions' => $this->filter(fn (CartItem $item) => $item->hasConditions())->count(),
        ];
    }

    public function whereQuantityAbove(int $threshold): static
    {
        return $this->filter(fn (CartItem $item) => $item->quantity > $threshold);
    }

    /**
     * Group items by attribute value
     *
     * @return Collection<string, static>
     */
    public function groupByAttribute(string $attribute): Collection
    {
        return $this->groupBy(fn (CartItem $item) => $item->getAttribute($attribute));
    }

    public function whereModel(string $modelClass): static
    {
        return $this->filter(fn (CartItem $item) => $item->isAssociatedWith($modelClass));
    }

    /**
     * Get subtotal of all items with item-level conditions applied (in cents)
     *
     * @internal For internal calculations only
     */
    protected function getSubtotal(): int
    {
        return (int) $this->sum(fn ($item) => $item->getRawSubtotal());
    }

    /**
     * Get subtotal of all items without any conditions (in cents)
     *
     * @internal For internal calculations only
     */
    protected function getSubtotalWithoutConditions(): int
    {
        return (int) $this->sum(fn ($item) => $item->getRawSubtotalWithoutConditions());
    }
}
