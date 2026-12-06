<?php

declare(strict_types=1);

use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;

uses(CashierChipTestCase::class);

describe('InteractsWithPaymentBehavior', function (): void {
    it('defaults to incomplete and supports every explicit payment behavior', function (): void {
        $subscription = new Subscription;

        $this->assertEquals('default_incomplete', $subscription->paymentBehavior());

        $subscription->allowPaymentFailures();
        $this->assertEquals(Subscription::PAYMENT_BEHAVIOR_ALLOW_INCOMPLETE, $subscription->paymentBehavior());

        $subscription->pendingIfPaymentFails();
        $this->assertEquals(Subscription::PAYMENT_BEHAVIOR_PENDING_IF_INCOMPLETE, $subscription->paymentBehavior());

        $subscription->errorIfPaymentFails();
        $this->assertEquals(Subscription::PAYMENT_BEHAVIOR_ERROR_IF_INCOMPLETE, $subscription->paymentBehavior());

        $subscription->setPaymentBehavior('custom_behavior');
        $this->assertEquals('custom_behavior', $subscription->paymentBehavior());

        $subscription->defaultIncomplete();
        $this->assertEquals(Subscription::PAYMENT_BEHAVIOR_DEFAULT_INCOMPLETE, $subscription->paymentBehavior());
    });
});
