<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Runtime;

use AIArmada\Cart\Models\CartItem;
use Illuminate\Support\Collection;

interface ProductMatcherInterface
{
    /**
     * Create a matcher from configuration array.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self;

    public function matches(CartItem $item): bool;

    /**
     * Filter a collection of cart items to only those matching this matcher.
     *
     * @param  Collection<int, CartItem>  $items
     * @return Collection<int, CartItem>
     */
    public function filter(Collection $items): Collection;

    /**
     * Get all matching items from a collection, with optional limit.
     *
     * @param  Collection<int, CartItem>  $items
     * @return Collection<int, CartItem>
     */
    public function getMatchingItems(Collection $items, ?int $limit = null): Collection;

    public function getType(): string;

    /**
     * Convert matcher configuration to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
