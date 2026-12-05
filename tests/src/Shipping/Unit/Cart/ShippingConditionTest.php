<?php

declare(strict_types=1);

use AIArmada\Shipping\Features\Rates\EntryPoints\Cart\ShippingCondition;

it('exposes shipping quote attributes and converts to a cart condition', function (): void {
    $condition = new ShippingCondition(
        name: 'Standard Shipping',
        type: 'shipping',
        value: 1050,
        attributes: [
            'carrier' => 'jnt',
            'service' => 'express',
            'estimated_days' => 5,
            'quote_id' => 'QUOTE123',
            'currency' => 'MYR',
            'order' => 100,
        ],
    );

    $cartCondition = $condition->asCartCondition();

    expect($cartCondition->getName())->toBe('Standard Shipping')
        ->and($cartCondition->getType())->toBe('shipping')
        ->and($cartCondition->getValue())->toBe(1050)
        ->and($cartCondition->getOrder())->toBe(100)
        ->and($condition->getCarrier())->toBe('jnt')
        ->and($condition->getService())->toBe('express')
        ->and($condition->getEstimatedDays())->toBe(5)
        ->and($condition->getQuoteId())->toBe('QUOTE123')
        ->and($condition->isFreeShipping())->toBeFalse()
        ->and($condition->getFormattedValue())->toBe('10.50 MYR');
});

it('detects and formats free shipping', function (): void {
    $condition = new ShippingCondition(
        name: 'Free Shipping',
        type: 'shipping',
        value: 0,
    );

    expect($condition->isFreeShipping())->toBeTrue()
        ->and($condition->getFormattedValue())->toBe('FREE');
});
