<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\Conditions\Pipeline\ConditionPipelineResult;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;

trait CalculatesTotals
{
    /**
     * Get cart subtotal (with item-level and subtotal-targeted conditions applied) - returns Money object for chaining
     */
    public function subtotal(): Money
    {
        return $this->getSubtotal();
    }

    /**
     * Get cart subtotal without any conditions (raw base prices) - returns Money object for chaining
     */
    public function subtotalWithoutConditions(): Money
    {
        return $this->getSubtotalWithoutConditions();
    }

    /**
     * Get cart total with all conditions applied (item + subtotal + total-level) - returns Money object for chaining
     */
    public function total(): Money
    {
        return $this->getTotal();
    }

    /**
     * Get cart total without any conditions (raw base prices) - returns Money object for chaining
     */
    public function totalWithoutConditions(): Money
    {
        return $this->getSubtotalWithoutConditions();
    }

    /**
     * Get savings (sum of discount condition impacts) - returns Money object for chaining
     */
    public function savings(): Money
    {
        return $this->moneyFromMinor($this->getPricingResult()->discountTotal());
    }

    /**
     * Get total quantity of all items
     */
    public function getTotalQuantity(): int
    {
        return $this->getItems()->sum('quantity');
    }

    /**
     * Get count of unique items in cart
     */
    public function countItems(): int
    {
        return $this->getItems()->count();
    }

    /**
     * Get raw total in cents (for internal use in events and storage serialization)
     */
    public function getRawTotal(): int
    {
        return $this->getTotalWithLazyPipeline();
    }

    /**
     * Get raw subtotal in cents (for internal use in events and storage serialization)
     */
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

    /**
     * Get raw cart subtotal in cents without any conditions (for internal use like events)
     */
    public function getRawSubtotalWithoutConditions(): int
    {
        return (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());
    }

    /**
     * Get raw total in cents without any conditions (for internal use in rule evaluation)
     * This prevents circular dependency when dynamic conditions need to check the total
     */
    public function getRawTotalWithoutConditions(): int
    {
        return $this->getRawSubtotalWithoutConditions();
    }

    /**
     * Count items in cart (total quantity, shopping-cart style)
     */
    public function count(): int
    {
        return $this->getTotalQuantity();
    }

    /**
     * Get cart subtotal with item-level conditions and subtotal-targeted cart conditions applied
     */
    protected function getSubtotal(): Money
    {
        $finalAmount = $this->getSubtotalWithLazyPipeline();

        return $this->moneyFromMinor((int) $finalAmount);
    }

    /**
     * Get cart subtotal without any conditions
     */
    protected function getSubtotalWithoutConditions(): Money
    {
        $totalAmount = (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());

        return $this->moneyFromMinor($totalAmount);
    }

    /**
     * Get cart total without any conditions (for rule evaluation)
     */
    protected function getTotalWithoutConditions(): Money
    {
        $totalAmount = (int) $this->getItems()->sum(fn (CartItem $item) => $item->getRawSubtotalWithoutConditions());

        return $this->moneyFromMinor($totalAmount);
    }

    /**
     * Get cart total with all conditions applied
     */
    protected function getTotal(): Money
    {
        $finalAmount = $this->getTotalWithLazyPipeline();

        return $this->moneyFromMinor((int) $finalAmount);
    }

    private function moneyFromMinor(int $amount): Money
    {
        return new Money(
            $amount,
            new Currency($this->currency()),
            false,
        );
    }
}
