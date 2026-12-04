<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\CashierChip\Testing\FakeChipCollectService;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;

uses(CashierChipTestCase::class);

describe('Cashier', function (): void {
    afterEach(function (): void {
        Cashier::restoreOctaneDefaults();
    });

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

    it('chip returns fake', function (): void {
        $chip = Cashier::chip();

        $this->assertInstanceOf(FakeChipCollectService::class, $chip);
    });

    it('ignore routes', function (): void {
        Cashier::ignoreRoutes();

        $this->assertFalse(Cashier::$registersRoutes);
    });

    it('keep past due subscriptions active', function (): void {
        Cashier::keepPastDueSubscriptionsActive();

        $this->assertFalse(Cashier::$deactivatePastDue);
    });

    it('keep incomplete subscriptions active', function (): void {
        Cashier::keepIncompleteSubscriptionsActive();

        $this->assertFalse(Cashier::$deactivateIncomplete);
    });

    it('use customer model', function (): void {
        $original = Cashier::$customerModel;

        Cashier::useCustomerModel(User::class);

        $this->assertEquals(User::class, Cashier::$customerModel);

        Cashier::useCustomerModel($original);
    });

    it('use subscription model', function (): void {
        $original = Cashier::$subscriptionModel;

        Cashier::useSubscriptionModel(Subscription::class);

        $this->assertEquals(Subscription::class, Cashier::$subscriptionModel);

        Cashier::useSubscriptionModel($original);
    });

    it('use subscription item model', function (): void {
        $original = Cashier::$subscriptionItemModel;

        Cashier::useSubscriptionItemModel(SubscriptionItem::class);

        $this->assertEquals(SubscriptionItem::class, Cashier::$subscriptionItemModel);

        Cashier::useSubscriptionItemModel($original);
    });

    it('reset fake', function (): void {
        $client = Cashier::chip()->getFakeClient();
        $client->createPurchase(['purchase' => ['currency' => 'MYR']], 'cashier-reset');

        expect($client->getPurchases())->toHaveCount(1);

        Cashier::resetFake();

        expect($client->getPurchases())->toBeEmpty();
    });
});
