<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;

uses(CashierChipTestCase::class);

describe('ManagesInvoices', function (): void {
    it('invoices returns empty without chip id', function (): void {
        $user = new User(['email' => 'test@example.com']);

        $invoices = $user->invoices();

        $this->assertCount(0, $invoices);
        $this->assertCount(0, $user->invoicesIncludingPending());
    });

    it('find invoice returns null on error', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $invoice = $user->findInvoice('non_existent_invoice');

        $this->assertNull($invoice);
    });

    it('upcoming invoice returns null without subscription', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $invoice = $user->upcomingInvoice();

        $this->assertNull($invoice);
    });

    it('tab stores items', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $result = $user->tab('Test Item', 1000);

        $this->assertSame($user, $result);
        $this->assertIsArray($user->tabs);
        $this->assertCount(1, $user->tabs);
        $this->assertEquals('Test Item', $user->tabs[0]['name']);
        $this->assertEquals(1000, $user->tabs[0]['price']);
        $this->assertSame(1, $user->tabs[0]['quantity']);

        $user->tab('Second Item', 2000, ['quantity' => 5]);

        $this->assertCount(2, $user->tabs);
        $this->assertSame(['name' => 'Second Item', 'price' => 2000, 'quantity' => 5], $user->tabs[1]);
    });

    it('invoice throws without tabs', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $user->invoice();
    })->throws(Exception::class, 'No items to invoice');
});
