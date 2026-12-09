<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineResult;
use AIArmada\Cart\Support\CartMoney;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;

trait CalculatesTotals
{
    public function subtotal(): Money
    {
        return $this->getSubtotal();
    }

    public function subtotalWithoutConditions(): Money
    {
        return $this->getSubtotalWithoutConditions();
    }

    public function total(): Money
    {
        return $this->getTotal();
    }

    public function totalWithoutConditions(): Money
    {
        return $this->getSubtotalWithoutConditions();
    }

    public function savings(): Money
    {
        $withoutConditions = $this->getSubtotalWithoutConditions();
        $withConditions = $this->getTotal();

        $savings = $withoutConditions->subtract($withConditions);

        return $savings->isNegative() || $savings->isZero() ? $this->moneyFromMinor(0) : $savings;
    }

    public function getTotalQuantity(): int
    {
        return $this->getItems()->sum('quantity');
    }

    public function countItems(): int
    {
        return $this->getItems()->count();
    }

    public function getRawTotal(): int
    {
        return $this->getTotalWithLazyPipeline();
    }

    public function getRawSubtotal(): int
    {
        return $this->getSubtotalWithLazyPipeline();
    }

    public function getRawShippingTotal(): int
    {
        return $this->getPricingResult()->shippingTotal();
    }

    public function getPricingResult(): ConditionPipelineResult
    {
        return $this->evaluatePipelineWithCaching();
    }

    public function getRawSubtotalWithoutConditions(): int
    {
        return (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());
    }

    public function getRawTotalWithoutConditions(): int
    {
        return $this->getRawSubtotalWithoutConditions();
    }

    public function count(): int
    {
        return $this->getTotalQuantity();
    }

    protected function getSubtotal(): Money
    {
        $finalAmount = $this->getSubtotalWithLazyPipeline();

        return $this->moneyFromMinor((int) $finalAmount);
    }

    protected function getSubtotalWithoutConditions(): Money
    {
        $totalAmount = (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());

        return $this->moneyFromMinor($totalAmount);
    }

    protected function getTotalWithoutConditions(): Money
    {
        $totalAmount = (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());

        return $this->moneyFromMinor($totalAmount);
    }

    protected function getTotal(): Money
    {
        $finalAmount = $this->getTotalWithLazyPipeline();

        return $this->moneyFromMinor((int) $finalAmount);
    }

    private function moneyFromMinor(int $amount): Money
    {
        return new Money(
            $amount,
            new Currency(CartMoney::currency()),
            false,
        );
    }
}
