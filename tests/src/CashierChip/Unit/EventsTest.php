<?php

declare(strict_types=1);

use AIArmada\CashierChip\Events\PaymentFailed;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Events\SubscriptionCanceled;
use AIArmada\CashierChip\Events\SubscriptionCreated;
use AIArmada\CashierChip\Events\SubscriptionRenewalFailed;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use AIArmada\Commerce\Tests\CashierChip\Fixtures\User;
use AIArmada\CommerceSupport\Data\RecordReference;

uses(CashierChipTestCase::class);

it('preserves billable and purchase payloads on payment events', function (): void {
    $billable = new User(['id' => 1, 'name' => 'Test']);
    $paid = ['id' => 'test-purchase'];
    $failed = ['id' => 'test-purchase', 'error' => 'declined'];

    foreach ([new PaymentSucceeded($billable, $paid), new PaymentFailed($billable, $failed)] as $event) {
        expect($event->billable)->toBe($billable)
            ->and($event->purchase)->toBe($event instanceof PaymentSucceeded ? $paid : $failed);
    }
});

it('preserves subscription references and renewal outcomes on subscription events', function (): void {
    $subscription = new RecordReference('subscription', 'test-sub-id');
    $created = new SubscriptionCreated($subscription);
    $canceled = new SubscriptionCanceled($subscription);
    $failed = new SubscriptionRenewalFailed($subscription, 'Payment declined');
    $renewed = new SubscriptionRenewed($subscription, 'test-purchase');

    foreach ([$created, $canceled, $failed, $renewed] as $event) {
        expect($event->subscription)->toBe($subscription);
    }

    expect($failed->reason)->toBe('Payment declined')
        ->and($renewed->purchaseId)->toBe('test-purchase');
});
