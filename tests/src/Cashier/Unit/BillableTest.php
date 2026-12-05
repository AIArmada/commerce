<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('reports a generic trial only while its end date is in the future', function (): void {
    $user = $this->createUser();

    expect($user->onGenericTrial())->toBeFalse();

    $user->trial_ends_at = now()->addDays(7);
    $user->save();

    expect($user->refresh()->onGenericTrial())->toBeTrue();

    $user->trial_ends_at = now()->subDay();
    $user->save();

    expect($user->refresh()->onGenericTrial())->toBeFalse();
});
