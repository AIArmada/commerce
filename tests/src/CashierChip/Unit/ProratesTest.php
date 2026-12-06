<?php

declare(strict_types=1);

use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('Prorates', function (): void {
    it('defaults to proration and supports explicit behavior transitions', function (): void {
        $subscription = new Subscription;

        $this->assertEquals('create_prorations', $subscription->prorateBehavior());

        $subscription->noProrate();
        $this->assertEquals('none', $subscription->prorateBehavior());

        $subscription->prorate();
        $this->assertEquals('create_prorations', $subscription->prorateBehavior());

        $subscription->alwaysInvoice();
        $this->assertEquals('always_invoice', $subscription->prorateBehavior());

        $subscription->setProrationBehavior('custom_behavior');
        $this->assertEquals('custom_behavior', $subscription->prorateBehavior());
    });
});
