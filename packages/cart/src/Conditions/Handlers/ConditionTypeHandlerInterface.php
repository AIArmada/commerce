<?php

declare(strict_types=1);

namespace AIArmada\Cart\Conditions\Handlers;

use AIArmada\Cart\Cart;

interface ConditionTypeHandlerInterface
{
    public function type(): string;

    public function isSingleton(): bool;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function beforeAdd(Cart $cart, array &$attributes): void;

    public function get(Cart $cart): mixed;

    public function remove(Cart $cart): void;
}
