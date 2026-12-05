<?php

declare(strict_types=1);

use AIArmada\Cashier\Exceptions\Gateway\GatewayNotFoundException;
use AIArmada\Cashier\Exceptions\InsufficientStockException;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('describes missing gateways and drivers', function (): void {
    expect((new GatewayNotFoundException)->getMessage())->toBe('Gateway not found.')
        ->and(GatewayNotFoundException::forGateway('paypal')->getMessage())->toContain('paypal', 'not found')
        ->and(GatewayNotFoundException::forDriver('custom')->getMessage())->toContain('custom', 'driver', 'not found');
});

it('preserves insufficient stock exception messages and item details', function (): void {
    $exception = new InsufficientStockException('Not enough stock');

    expect($exception->getMessage())->toBe('Not enough stock')
        ->and($exception->getInsufficientItems())->toBe([]);

    $items = [
        ['sku' => 'SKU001', 'requested' => 5, 'available' => 2],
        ['sku' => 'SKU002', 'requested' => 10, 'available' => 0],
    ];
    $exception = new InsufficientStockException('Insufficient stock for some items', $items);

    expect($exception->getMessage())->toBe('Insufficient stock for some items')
        ->and($exception->getInsufficientItems())->toBe($items);
});
