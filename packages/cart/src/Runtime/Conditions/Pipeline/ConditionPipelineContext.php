<?php

declare(strict_types=1);

namespace AIArmada\Cart\Runtime\Conditions\Pipeline;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;

final class ConditionPipelineContext
{
    private ?int $initialAmount = null;

    private ?ConditionPipelineState $state = null;

    private readonly ?int $explicitInitialAmount;

    private readonly bool $explicitConditions;

    public function __construct(
        private Cart $cart,
        private ?CartConditionCollection $conditions = null,
        ?int $initialAmount = null,
        private readonly ?CartCollection $items = null,
    ) {
        $this->explicitConditions = $conditions !== null;
        $this->explicitInitialAmount = $initialAmount;
        $this->conditions ??= $cart->getConditions();
        $this->initialAmount = $initialAmount;
    }

    public static function fromCart(Cart $cart, ?int $initialAmount = null): self
    {
        return new self($cart, null, $initialAmount);
    }

    public function cart(): Cart
    {
        return $this->cart;
    }

    public function conditions(): CartConditionCollection
    {
        return $this->conditions ??= $this->cart->getConditions();
    }

    public function invalidate(): void
    {
        $this->resetState();

        if (! $this->explicitConditions) {
            $this->conditions = null;
        }
    }

    public function resetState(): void
    {
        $this->state = null;
        $this->initialAmount = $this->explicitInitialAmount;
    }

    public function state(): ConditionPipelineState
    {
        return $this->state ??= new ConditionPipelineState($this->items ?? $this->cart->getItems());
    }

    public function initialAmount(): int
    {
        if ($this->initialAmount !== null) {
            return $this->initialAmount;
        }

        $this->initialAmount = (int) array_sum($this->state()->itemTotals());

        return $this->initialAmount;
    }
}
