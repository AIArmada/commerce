<?php

declare(strict_types=1);

use AIArmada\Cashier\GatewayManager;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

describe('GatewayManager - Additional Coverage', function (): void {
    describe('dynamic method calls', function (): void {
        it('proxies method calls to default driver', function (): void {
            $manager = app(GatewayManager::class);

            $name = $manager->name();

            expect($name)->toBe('stripe');
        });
    });

    describe('getGatewayConfig', function (): void {
        it('returns empty array for unconfigured gateway', function (): void {
            $manager = app(GatewayManager::class);
            $config = $manager->getGatewayConfig('nonexistent');

            expect($config)->toBeArray()
                ->and($config)->toBeEmpty();
        });
    });

    describe('driver', function (): void {
        it('can forget resolved drivers between long-lived requests', function (): void {
            $manager = app(GatewayManager::class);

            $manager->driver('stripe');
            expect($manager->getDrivers())->toHaveKey('stripe');

            $manager->forgetDrivers();

            expect($manager->getDrivers())->toBeEmpty();
        });
    });
});
