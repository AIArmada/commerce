<?php

declare(strict_types=1);

use AIArmada\Cashier\Cashier;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;

uses(CashierTestCase::class);

describe('Cashier', function (): void {
    afterEach(function (): void {
        Cashier::$deactivatePastDue = true;
        Cashier::$deactivateIncomplete = true;
    });

    it('exposes the resolved gateway manager and default configuration', function (): void {
        expect(Cashier::manager())->toBe(app(GatewayManager::class))
            ->and(Cashier::defaultGateway())->toBe('stripe')
            ->and(Cashier::availableGateways())->toContain('stripe', 'chip')
            ->and(Cashier::defaultCurrency())->toBe('USD');
    });

    it('can use a custom customer model', function (): void {
        Cashier::useCustomerModel(User::class);

        expect(Cashier::$customerModel)->toBe(User::class)
            ->and(config('cashier.models.billable'))->toBe(User::class);
    });

    it('configures past due and incomplete deactivation independently', function (): void {
        Cashier::deactivatePastDue(true);
        Cashier::deactivateIncomplete(true);

        expect(Cashier::$deactivatePastDue)->toBeTrue()
            ->and(Cashier::$deactivateIncomplete)->toBeTrue();

        Cashier::deactivatePastDue(false);

        expect(Cashier::$deactivatePastDue)->toBeFalse()
            ->and(Cashier::$deactivateIncomplete)->toBeTrue();

        Cashier::deactivateIncomplete(false);

        expect(Cashier::$deactivateIncomplete)->toBeFalse()
            ->and(Cashier::$deactivatePastDue)->toBeFalse();
    });
});
