<?php

declare(strict_types=1);

use AIArmada\CashierChip\Billing\SubscriptionBuilder;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Commerce\Tests\CashierChip\CashierChipTestCase;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\MorphMany;

uses(CashierChipTestCase::class);

describe('ManagesSubscriptions', function (): void {
    it('new subscription returns builder', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $builder = $user->newSubscription('default', 'price_123');

        $this->assertInstanceOf(SubscriptionBuilder::class, $builder);
    });

    it('recognizes an expired generic trial', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123', 'trial_ends_at' => Carbon::now()->subDay()]);

        $this->assertFalse($user->onGenericTrial());
        $this->assertTrue($user->hasExpiredGenericTrial());
    });

    it('trial ends at returns model trial', function (): void {
        $trialDate = Carbon::now()->addDays(7);
        $user = $this->createUser(['chip_id' => 'cli_123', 'trial_ends_at' => $trialDate]);

        $this->assertEquals($trialDate->toDateTimeString(), $user->trialEndsAt()->toDateTimeString());
    });

    it('returns empty subscription and tax state for a customer without subscriptions', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);

        $this->assertNull($user->subscription('default'));
        $this->assertInstanceOf(MorphMany::class, $user->subscriptions());
        $this->assertFalse($user->hasExpiredTrial('default'));
        $this->assertFalse($user->hasIncompletePayment('default'));
        $this->assertFalse($user->subscribedToProduct('prod_123'));
        $this->assertFalse($user->subscribedToPrice('price_123'));
        $this->assertFalse($user->onProduct('prod_123'));
        $this->assertFalse($user->onPrice('price_123'));
        $this->assertEquals([], $user->taxRates());
        $this->assertEquals([], $user->priceTaxRates());
    });

    it('has incomplete payment with past due subscription', function (): void {
        $user = $this->createUser(['chip_id' => 'cli_123']);
        Subscription::factory()->for($user, 'billable')->create([
            'type' => 'default',
            'chip_status' => SubscriptionStatus::PastDue,
        ]);

        $this->assertTrue($user->hasIncompletePayment('default'));
    });
});
