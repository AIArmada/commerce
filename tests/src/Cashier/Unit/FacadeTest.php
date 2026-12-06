<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('delegates gateway operations through the resolved facade manager', function (): void {
    $manager = app(GatewayManager::class);

    expect(Cashier::getFacadeRoot())->toBe($manager)
        ->and(Cashier::gateway('stripe'))->toBeInstanceOf(StripeGateway::class)
        ->and(Cashier::gateway('stripe'))->toBe($manager->gateway('stripe'))
        ->and(Cashier::getDefaultDriver())->toBe('stripe')
        ->and(Cashier::supportedGateways())->toContain('stripe', 'chip')
        ->and(Cashier::supportsGateway('stripe'))->toBeTrue()
        ->and(Cashier::supportsGateway('chip'))->toBeTrue()
        ->and(Cashier::supportsGateway('paypal'))->toBeFalse()
        ->and(Cashier::getGatewayConfig('stripe')['driver'])->toBe('stripe');
});
