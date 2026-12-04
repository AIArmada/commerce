<?php

declare(strict_types=1);

use AIArmada\Cashier\Cashier;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

describe('Cashier Class - Additional Coverage', function (): void {
    describe('gateway', function (): void {
        it('returns gateway via static method', function (): void {
            $gateway = Cashier::gateway();

            expect($gateway)->toBeInstanceOf(GatewayContract::class);
        });

        it('returns specific gateway via static method', function (): void {
            $gateway = Cashier::gateway('chip');

            expect($gateway->name())->toBe('chip');
        });
    });
});
