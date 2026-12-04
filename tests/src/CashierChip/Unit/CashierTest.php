<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Facades\CashierChip;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('Cashier', function (): void {
    it('find billable returns null without chip id', function (): void {
        $result = Cashier::findBillable(null);

        $this->assertNull($result);
    });

    it('find billable returns user', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_find_test_123']);

        $result = Cashier::findBillable('cli_find_test_123');

        $this->assertNotNull($result);
        $this->assertEquals($user->id, $result->id);
    });

    it('resolves the billing facade and resets the active fake service', function (): void {
        expect(CashierChip::getFacadeRoot())->toBeInstanceOf(Cashier::class)
            ->and(Cashier::chip())->toBe($this->fakeChip);

        $client = $this->fakeChip->getFakeClient();
        $client->createPurchase(['purchase' => ['currency' => 'MYR']], 'cashier-reset');

        expect($client->getPurchases())->toHaveCount(1);

        Cashier::resetFake();

        expect($client->getPurchases())->toBeEmpty();
    });
});
