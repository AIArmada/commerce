<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Facades\CashierChip;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('FacadeAlias', function (): void {
    it('cashier chip facade resolves billing cashier', function (): void {
        $this->assertInstanceOf(Cashier::class, CashierChip::getFacadeRoot());
    });
});
