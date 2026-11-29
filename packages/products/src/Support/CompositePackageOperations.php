<?php

declare(strict_types=1);

namespace AIArmada\Products\Support;

use AIArmada\Products\Models\Product;
use Closure;

final class CompositePackageOperations
{
    private int $shippingSyncSuspensions = 0;

    /** @var array<string, int> */
    private array $deletingProducts = [];

    public function withoutShippingSync(Closure $callback): mixed
    {
        $this->shippingSyncSuspensions++;

        try {
            return $callback();
        } finally {
            $this->shippingSyncSuspensions--;
        }
    }

    public function shippingSyncSuspended(): bool
    {
        return $this->shippingSyncSuspensions > 0;
    }

    public function whileDeletingProduct(Product $product, Closure $callback): mixed
    {
        $key = (string) $product->getKey();
        $this->deletingProducts[$key] = ($this->deletingProducts[$key] ?? 0) + 1;

        try {
            return $callback();
        } finally {
            $this->deletingProducts[$key]--;

            if ($this->deletingProducts[$key] <= 0) {
                unset($this->deletingProducts[$key]);
            }
        }
    }

    public function isDeletingProduct(Product | string $product): bool
    {
        $key = $product instanceof Product ? (string) $product->getKey() : $product;

        return ($this->deletingProducts[$key] ?? 0) > 0;
    }
}
