<?php

declare(strict_types=1);

use AIArmada\CashierChip\Features\PaymentMethods\FeatureServiceProvider as PaymentMethodsServiceProvider;
use AIArmada\CashierChip\Features\Subscriptions\Actions\CreateChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Api\CreateSubscription;
use AIArmada\CashierChip\Features\Subscriptions\FeatureServiceProvider as SubscriptionsServiceProvider;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

it('registers native Cashier CHIP feature providers and preserves declared resource ownership', function (): void {
    $root = dirname(__DIR__, 4) . '/packages/cashier-chip/src/Features';
    $subscriptions = json_decode((string) file_get_contents($root . '/Subscriptions/feature.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(app()->getProvider(PaymentMethodsServiceProvider::class))->toBeInstanceOf(PaymentMethodsServiceProvider::class)
        ->and(app()->getProvider(SubscriptionsServiceProvider::class))->toBeInstanceOf(SubscriptionsServiceProvider::class)
        ->and(app()->make(CreateSubscription::class))->toBeInstanceOf(CreateChipSubscription::class)
        ->and($subscriptions['owns'])->toContain('table:cashier_chip_renewal_attempts', 'table:cashier_chip_subscriptions', 'table:cashier_chip_subscription_items');
});
