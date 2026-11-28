<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\Chip\ChipSubscription as ChipSubscriptionWrapper;
use AIArmada\Cashier\Drivers\Stripe\StripeSubscription as StripeSubscriptionWrapper;
use AIArmada\Cashier\Exceptions\PaymentOperationRateLimitedException;
use AIArmada\Cashier\Support\PaymentOperationLimiter;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscriptionModel;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\OwnerScopedBillableUser;
use AIArmada\Commerce\Tests\Cashier\Fixtures\Tenant;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Cashier\Subscription as StripeSubscriptionModel;

uses(CashierTestCase::class);

beforeEach(function (): void {
    config()->set('cashier.models.billable', OwnerScopedBillableUser::class);
    config()->set('cashier.tests.owner.enabled', true);
    config()->set('commerce-support.owner.enabled', false);

    $this->owner = Tenant::query()->create(['name' => 'Wrapper owner']);
    $this->other = Tenant::query()->create(['name' => 'Wrapper other']);

    $this->billable = OwnerContext::withOwner($this->owner, fn () => OwnerScopedBillableUser::query()->create([
        'name' => 'Wrapper customer',
        'email' => 'wrapper-customer@example.com',
    ]));
});

it('rechecks the stripe subscription billable owner before mutations', function (): void {
    $native = new StripeSubscriptionModel;
    $native->forceFill([
        'id' => 1,
        'user_id' => $this->billable->getKey(),
        'type' => 'default',
        'stripe_id' => 'sub_wrapper_scope',
        'stripe_status' => 'active',
    ]);
    $native->setRelation('owner', $this->billable);

    $wrapper = new StripeSubscriptionWrapper($native);

    OwnerContext::withOwner($this->other, function () use ($wrapper, $native): void {
        expect(fn () => $wrapper->cancel())->toThrow(AuthorizationException::class)
            ->and(fn () => $wrapper->resume())->toThrow(AuthorizationException::class)
            ->and(fn () => $wrapper->swap('price_next'))->toThrow(AuthorizationException::class)
            ->and($native->ends_at)->toBeNull();
    });
});

it('rechecks the chip subscription billable owner and charge bounds', function (): void {
    $native = new ChipSubscriptionModel;
    $native->forceFill([
        'type' => 'default',
        'chip_id' => 'chip-wrapper-scope',
        'chip_status' => 'active',
    ]);
    $native->setRelation('billable', $this->billable);

    $wrapper = new ChipSubscriptionWrapper($native);

    OwnerContext::withOwner($this->other, function () use ($wrapper): void {
        expect(fn () => $wrapper->cancel())->toThrow(AuthorizationException::class)
            ->and(fn () => $wrapper->charge(1000))->toThrow(AuthorizationException::class);
    });

    OwnerContext::withOwner($this->owner, function () use ($wrapper): void {
        expect(fn () => $wrapper->charge(100_000_001))->toThrow(InvalidArgumentException::class);
    });
});

it('rate limits chip subscription charges before the native charge', function (): void {
    $native = new ChipSubscriptionModel;
    $native->forceFill([
        'type' => 'default',
        'chip_id' => 'chip-wrapper-rate',
        'chip_status' => 'active',
    ]);
    $native->setRelation('billable', $this->billable);

    $wrapper = new ChipSubscriptionWrapper($native);

    config()->set('cashier.payment_operations.rate_limiting', [
        'enabled' => true,
        'max_attempts' => 1,
        'decay_seconds' => 60,
    ]);

    RateLimiter::hit(PaymentOperationLimiter::key('chip', 'charge_subscription', $this->billable), 60);

    OwnerContext::withOwner($this->owner, function () use ($wrapper): void {
        expect(fn () => $wrapper->charge(1000))->toThrow(PaymentOperationRateLimitedException::class);
    });
});
