<?php

declare(strict_types=1);

use AIArmada\CashierChip\Concerns\InteractsWithChip;
use AIArmada\CashierChip\Testing\FakeChipCollectService;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('InteractsWithChip', function (): void {
    it('returns the same chip service instance across calls', function (): void {
        $testClass = new class
        {
            use InteractsWithChip;
        };

        $service = $testClass::chip();

        $this->assertInstanceOf(FakeChipCollectService::class, $service);
        $this->assertSame($service, $testClass::chip());
    });
});
