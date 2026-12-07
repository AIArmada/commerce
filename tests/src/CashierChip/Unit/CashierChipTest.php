<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use Illuminate\Container\Container;

uses(CashierChipTestCase::class);

it('restores boot-time static configuration between requests', function (): void {
    expect(Cashier::isFake())->toBeTrue();

    Cashier::ignoreRoutes();
    Cashier::keepPastDueSubscriptionsActive();
    Cashier::keepIncompleteSubscriptionsActive();
    Cashier::useCustomerModel(Subscription::class);
    Cashier::useSubscriptionModel(User::class);
    Cashier::useSubscriptionItemModel(User::class);

    expect(Cashier::$registersRoutes)->toBeFalse()
        ->and(Cashier::$deactivatePastDue)->toBeFalse()
        ->and(Cashier::$deactivateIncomplete)->toBeFalse()
        ->and(Cashier::$customerModel)->toBe(Subscription::class)
        ->and(Cashier::$subscriptionModel)->toBe(User::class)
        ->and(Cashier::$subscriptionItemModel)->toBe(User::class);

    Cashier::restoreOctaneDefaults();

    expect(Cashier::$registersRoutes)->toBeTrue()
        ->and(Cashier::$deactivatePastDue)->toBeTrue()
        ->and(Cashier::$deactivateIncomplete)->toBeTrue()
        ->and(Cashier::$customerModel)->toBe(User::class)
        ->and(Cashier::$subscriptionModel)->toBe(Subscription::class)
        ->and(Cashier::$subscriptionItemModel)->toBe(SubscriptionItem::class)
        ->and(Cashier::isFake())->toBeFalse()
        ->and(Cashier::getFake())->toBeNull();
});

it('keeps a fake confined to the application that created it', function (): void {
    $original = Container::getInstance();
    $fake = Cashier::getFake();

    expect($fake)->not->toBeNull();

    Container::setInstance(new Container);

    try {
        expect(Cashier::isFake())->toBeFalse()
            ->and(Cashier::getFake())->toBeNull();
    } finally {
        Container::setInstance($original);
    }

    expect(Cashier::getFake())->toBe($fake);
});

it('does not restore a fake from an Octane defaults snapshot', function (): void {
    Cashier::rememberOctaneDefaults();
    Cashier::restoreOctaneDefaults();

    expect(Cashier::isFake())->toBeFalse()
        ->and(Cashier::getFake())->toBeNull();
});
