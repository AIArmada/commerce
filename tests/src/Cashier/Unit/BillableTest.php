<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

describe('Billable Trait', function (): void {
    beforeEach(function (): void {
        $this->user = $this->createUser();
    });

    describe('onGenericTrial', function (): void {
        it('returns false when trial_ends_at is null', function (): void {
            $onTrial = $this->user->onGenericTrial();

            expect($onTrial)->toBeFalse();
        });

        it('returns false when trial has ended', function (): void {
            $this->user->trial_ends_at = now()->subDay();
            $this->user->save();

            $onTrial = $this->user->onGenericTrial();

            expect($onTrial)->toBeFalse();
        });

        it('returns true when trial is active', function (): void {
            $this->user->trial_ends_at = now()->addDays(7);
            $this->user->save();

            $onTrial = $this->user->onGenericTrial();

            expect($onTrial)->toBeTrue();
        });
    });
});
