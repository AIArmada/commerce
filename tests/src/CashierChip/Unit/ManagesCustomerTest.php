<?php

declare(strict_types=1);

use AIArmada\CashierChip\Exceptions\CustomerAlreadyCreated;
use AIArmada\CashierChip\Exceptions\InvalidCustomer;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('ManagesCustomer', function (): void {
    it('maps billable contact information and default billing settings', function (): void {
        config()->set('cashier-chip.currency', 'MYR');

        $user = $this->createUser([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '+60123456789',
            'chip_id' => 'cli_123',
        ]);

        expect($user->chipName())->toBe('John Doe')
            ->and($user->chipEmail())->toBe('john@example.com')
            ->and($user->chipPhone())->toBe('+60123456789')
            ->and($user->chipCountry())->toBe('MY')
            ->and($user->chipAddress())->toBe([])
            ->and($user->preferredCurrency())->toBe('MYR');

        config()->set('cashier-chip.currency', 'SGD');

        expect($user->preferredCurrency())->toBe('SGD');
    });

    it('reports the default balance and tax flags consistently', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        expect($user->balance())->toBeString()
            ->and($user->rawBalance())->toBe(0)
            ->and($user->hasBalance())->toBeFalse()
            ->and($user->hasNegativeBalance())->toBeFalse()
            ->and($user->isNotTaxExempt())->toBeTrue()
            ->and($user->isTaxExempt())->toBeFalse()
            ->and($user->reverseChargeApplies())->toBeFalse();
    });

    it('create as chip customer throws if exists', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $user->createAsChipCustomer();
    })->throws(CustomerAlreadyCreated::class);

    it('as chip customer throws if not exists', function (): void {
        $user = $this->createUser(['email' => 'test@example.com']);

        $user->asChipCustomer();
    })->throws(InvalidCustomer::class);

    it('update chip customer throws if not exists', function (): void {
        $user = $this->createUser(['email' => 'test@example.com']);

        $user->updateChipCustomer(['full_name' => 'New Name']);
    })->throws(InvalidCustomer::class);
});
