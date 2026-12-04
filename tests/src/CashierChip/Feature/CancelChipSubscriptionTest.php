<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\CashierChip\Feature;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\SubscriptionCanceled;
use AIArmada\CashierChip\Events\SubscriptionRenewalFailed;
use AIArmada\CashierChip\Features\Subscriptions\Actions\CancelChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Commerce\Tests\TestCase;
use Illuminate\Support\Facades\Event;

\uses(TestCase::class);
describe('CancelChipSubscription', function (): void {
    it('cancels a subscription and dispatches event', function (): void {
        Event::fake();

        $subscription = Subscription::factory()->create([
            'billable_type' => 'user',
            'billable_id' => '01920000-0000-7000-8000-000000000824',
            'chip_status' => SubscriptionStatus::Active,
        ]);

        CancelChipSubscription::run($subscription);

        $subscription->refresh();

        expect($subscription->chip_status)->toBe(SubscriptionStatus::Canceled);
        expect($subscription->ends_at)->not->toBeNull();

        Event::assertDispatched(SubscriptionCanceled::class);
    });

    it('marks subscription as past due and dispatches renewal failure', function (): void {
        Event::fake();

        $subscription = Subscription::factory()->create([
            'billable_type' => 'user',
            'billable_id' => '01920000-0000-7000-8000-000000000824',
            'chip_status' => SubscriptionStatus::Active,
        ]);

        CancelChipSubscription::make()->markPastDue($subscription, 'Card declined');

        $subscription->refresh();

        expect($subscription->chip_status)->toBe(SubscriptionStatus::PastDue);

        Event::assertDispatched(SubscriptionRenewalFailed::class, function (SubscriptionRenewalFailed $event): bool {
            return str_contains($event->reason, 'Card declined');
        });
    });
});
