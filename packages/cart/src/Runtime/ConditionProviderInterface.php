<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\CartCondition;

interface ConditionProviderInterface
{
    /**
     * Get conditions applicable to the cart.
     *
     * @return array<CartCondition>
     */
    public function getConditionsFor(Cart $cart): array;

    public function validate(CartCondition $condition, Cart $cart): bool;

    public function getType(): string;

    public function getPriority(): int;
}
