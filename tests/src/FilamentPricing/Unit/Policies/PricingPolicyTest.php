<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\FilamentPricing\FilamentPricingServiceProvider;
use AIArmada\FilamentPricing\Policies\PriceListPolicy;
use AIArmada\FilamentPricing\Policies\PricePolicy;
use AIArmada\FilamentPricing\Policies\PriceTierPolicy;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Support\Facades\Gate;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    $provider = new FilamentPricingServiceProvider(app());
    $provider->register();
    $provider->boot();

    config()->set('pricing.owner.enabled', true);
    config()->set('pricing.owner.include_global', false);

    Gate::before(static fn (mixed $user): ?bool => $user instanceof User && $user->email === 'pricing-denied@example.com' ? false : true);
});

it('registers owner-aware pricing policies', function (): void {
    expect(Gate::getPolicyFor(PriceList::class))->toBeInstanceOf(PriceListPolicy::class)
        ->and(Gate::getPolicyFor(Price::class))->toBeInstanceOf(PricePolicy::class)
        ->and(Gate::getPolicyFor(PriceTier::class))->toBeInstanceOf(PriceTierPolicy::class);
});

it('scopes price list access to the owning context', function (): void {
    $ownerA = User::query()->create(['name' => 'A', 'email' => 'pricing-policy-a@example.com', 'password' => 'secret']);
    $ownerB = User::query()->create(['name' => 'B', 'email' => 'pricing-policy-b@example.com', 'password' => 'secret']);

    $listA = OwnerContext::withOwner($ownerA, fn (): PriceList => PriceList::query()->create([
        'name' => 'Policy List A', 'slug' => 'policy-list-a', 'currency' => 'MYR', 'is_active' => true,
    ]));
    $globalList = OwnerContext::withOwner(null, fn (): PriceList => PriceList::query()->create([
        'name' => 'Policy Global', 'slug' => 'policy-global', 'currency' => 'MYR', 'is_active' => true,
    ]));

    $policy = app(PriceListPolicy::class);

    expect(OwnerContext::withOwner($ownerA, fn (): bool => $policy->view($ownerA, $listA)))->toBeTrue()
        ->and(OwnerContext::withOwner($ownerA, fn (): bool => $policy->delete($ownerA, $listA)))->toBeTrue()
        ->and(OwnerContext::withOwner($ownerB, fn (): bool => $policy->view($ownerB, $listA)))->toBeFalse()
        ->and(OwnerContext::withOwner($ownerB, fn (): bool => $policy->update($ownerB, $listA)))->toBeFalse()
        ->and(OwnerContext::withOwner($ownerB, fn (): bool => $policy->view($ownerB, $globalList)))->toBeFalse()
        ->and($policy->viewAny($ownerA))->toBeTrue()
        ->and($policy->create($ownerA))->toBeTrue();
});

it('treats visible global pricing records as read only for tenants', function (): void {
    config()->set('pricing.owner.include_global', true);
    $owner = User::query()->create(['name' => 'Policy Tenant', 'email' => 'policy-tenant-global@example.com', 'password' => 'secret']);

    $records = OwnerContext::withOwner(null, function () use ($owner): array {
        $list = PriceList::query()->create(['name' => 'Global Retail', 'slug' => 'global-policy-retail']);
        $price = Price::query()->create([
            'price_list_id' => $list->id,
            'priceable_type' => $owner->getMorphClass(),
            'priceable_id' => $owner->getKey(),
            'amount' => 100,
        ]);
        $tier = PriceTier::query()->create([
            'price_list_id' => $list->id,
            'tierable_type' => $owner->getMorphClass(),
            'tierable_id' => $owner->getKey(),
            'min_quantity' => 2,
            'amount' => 90,
        ]);

        return [[$list, new PriceListPolicy], [$price, new PricePolicy], [$tier, new PriceTierPolicy]];
    });

    foreach ($records as [$record, $policy]) {
        OwnerContext::withOwner($owner, function () use ($owner, $record, $policy): void {
            expect($policy->view($owner, $record))->toBeTrue()
                ->and($policy->update($owner, $record))->toBeFalse()
                ->and($policy->delete($owner, $record))->toBeFalse()
                ->and($policy->duplicate($owner, $record))->toBeFalse();
        });

        expect(OwnerContext::withOwner(null, fn (): bool => $policy->update($owner, $record)))->toBeTrue();
    }
});

it('honors explicit global suppression in pricing read policies', function (): void {
    config()->set('pricing.owner.include_global', true);
    $owner = User::factory()->create();
    $list = OwnerContext::withOwner(null, fn (): PriceList => PriceList::query()->create([
        'name' => 'Suppressed global',
        'slug' => 'suppressed-global',
    ]));

    OwnerContext::withOwner($owner, function () use ($owner, $list): void {
        $policy = new PriceListPolicy;
        expect($policy->view($owner, $list))->toBeTrue();

        OwnerScopeOverride::withoutIncludeGlobal(function () use ($policy, $owner, $list): void {
            expect($policy->view($owner, $list))->toBeFalse();
        });
    });
});

it('never borrows permissions from the current session when authorizing a different actor', function (): void {
    $allowed = User::factory()->create();
    $denied = User::factory()->create(['email' => 'pricing-denied@example.com']);
    $this->actingAs($allowed);

    foreach ([new PricePolicy, new PriceListPolicy, new PriceTierPolicy] as $policy) {
        expect($policy->viewAny($allowed))->toBeTrue()
            ->and($policy->viewAny($denied))->toBeFalse()
            ->and($policy->create($denied))->toBeFalse()
            ->and($policy->viewAny(null))->toBeFalse();
    }
});
