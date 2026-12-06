<?php

declare(strict_types=1);

use AIArmada\Cashier\GatewayManager;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('detects and exposes Stripe when laravel/cashier is installed', function (): void {
    expect(app(GatewayDetector::class)->isAvailable('stripe'))->toBeTrue();

    config()->set('cashier.gateways', [
        'stripe' => ['driver' => 'stripe'],
        'chip' => ['driver' => 'chip'],
    ]);

    $manager = app(GatewayManager::class);

    expect($manager->supportedGateways())->toContain('stripe')
        ->and($manager->supportsGateway('stripe'))->toBeTrue();
});
