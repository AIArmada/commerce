<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveTrackedProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;

uses(SignalsTestCase::class);

it('resolves the single active property for an owner', function (): void {
    $owner = User::query()->firstOrFail();

    $property = TrackedProperty::query()->create([
        'name' => 'Primary Property',
        'slug' => 'primary-property',
        'write_key' => 'primary-property-key',
        'type' => 'website',
        'is_active' => true,
    ]);

    $resolver = app(ResolveTrackedProperty::class);

    expect($resolver->resolveForOwner($owner)?->is($property))->toBeTrue();
});

it('returns null when an owner has multiple active matching properties', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Property One',
        'slug' => 'property-one',
        'write_key' => 'property-one-key',
        'type' => 'website',
        'is_active' => true,
    ]);

    TrackedProperty::query()->create([
        'name' => 'Property Two',
        'slug' => 'property-two',
        'write_key' => 'property-two-key',
        'type' => 'website',
        'is_active' => true,
    ]);

    $resolver = app(ResolveTrackedProperty::class);

    expect($resolver->resolveForOwner($owner))->toBeNull();
});

it('ignores properties belonging to other owners when resolving', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Other Property Owner',
        'email' => 'other-property-owner@signals.test',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner Property',
        'slug' => 'owner-property',
        'write_key' => 'owner-property-key',
        'type' => 'website',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Other Owner Property',
            'slug' => 'other-owner-property',
            'write_key' => 'other-owner-property-key',
            'type' => 'website',
            'is_active' => true,
        ]);
    });

    $resolver = app(ResolveTrackedProperty::class);

    expect($resolver->resolveForOwner($owner)?->is($property))->toBeTrue();
});

it('auto-creates a deterministic tracked property only for explicitly enabled integrations', function (): void {
    $owner = User::query()->firstOrFail();
    $resolver = app(ResolveTrackedProperty::class);

    expect($resolver->resolveForOwner($owner, integration: 'cart'))->toBeNull();

    config()->set('signals.integrations.cart.enabled', true);
    config()->set('signals.integrations.cart.tracked_property.auto_create', true);
    config()->set('signals.integrations.cart.tracked_property.slug', 'commerce-cart');
    config()->set('signals.integrations.cart.tracked_property.name', 'Commerce Cart');

    $property = $resolver->resolveForOwner($owner, integration: 'cart');

    expect($property)->toBeInstanceOf(TrackedProperty::class)
        ->and($property?->slug)->toBe('commerce-cart')
        ->and($property?->settings['integration'] ?? null)->toBe('cart')
        ->and($resolver->resolveForOwner($owner, integration: 'cart')?->is($property))->toBeTrue();
});

it('does not reactivate or duplicate an inactive property with the configured slug', function (): void {
    $owner = User::query()->firstOrFail();
    config()->set('signals.integrations.cart.enabled', true);
    config()->set('signals.integrations.cart.tracked_property.auto_create', true);
    config()->set('signals.integrations.cart.tracked_property.slug', 'commerce-cart');

    $property = TrackedProperty::query()->create([
        'name' => 'Disabled',
        'slug' => 'commerce-cart',
        'type' => 'website',
        'is_active' => false,
    ]);

    expect(app(ResolveTrackedProperty::class)->resolveForOwner($owner, integration: 'cart'))->toBeNull()
        ->and($property->fresh()->is_active)->toBeFalse()
        ->and(TrackedProperty::query()->where('slug', 'commerce-cart')->count())->toBe(1);
});

it('resolves and provisions the configured browser property in explicit global context without a request', function (): void {
    config([
        'signals.integrations.browser.enabled' => true,
        'signals.integrations.browser.tracked_property.auto_create' => true,
        'signals.integrations.browser.tracked_property.slug' => 'configured-browser',
    ]);

    $owner = User::query()->firstOrFail();
    $tenantProperty = TrackedProperty::query()->create([
        'name' => 'Tenant Browser',
        'slug' => 'configured-browser',
        'type' => 'website',
        'is_active' => true,
    ]);

    OwnerContext::withOwner(null, function () use ($tenantProperty): void {
        $other = TrackedProperty::query()->create([
            'name' => 'Other Global Property',
            'slug' => 'other-global',
            'type' => 'website',
            'is_active' => true,
        ]);
        $resolver = app(BrowserPropertyResolver::class);

        $first = $resolver->resolve();
        $second = $resolver->resolve();
        $property = TrackedProperty::query()->globalOnly()->where('slug', 'configured-browser')->sole();

        expect($first?->id)->toBe($property->id)
            ->and($second?->id)->toBe($property->id)
            ->and($property->id)->not->toBe($other->id)
            ->and($property->id)->not->toBe($tenantProperty->id)
            ->and($property->owner_id)->toBeNull()
            ->and($property->owner_type)->toBeNull();

        $property->update(['is_active' => false]);

        expect($resolver->resolve())->toBeNull()
            ->and($property->refresh()->is_active)->toBeFalse();
    });

    expect(OwnerContext::withOwner($owner, fn () => app(BrowserPropertyResolver::class)->resolve()?->id))
        ->toBe($tenantProperty->id);
});

it('auto-creates the generic Website browser property from package defaults', function (): void {
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.tracked_property.auto_create', true);

    expect(config('signals.integrations.browser.tracked_property.slug'))->toBe('website')
        ->and(config('signals.integrations.browser.tracked_property.name'))->toBe('Website');

    OwnerContext::withOwner(null, function (): void {
        $property = app(BrowserPropertyResolver::class)->resolve();
        expect($property)->not->toBeNull();
        $row = TrackedProperty::query()->globalOnly()->whereKey($property->id)->sole();
        expect($row->slug)->toBe('website')
            ->and($row->name)->toBe('Website')
            ->and($row->settings)->toMatchArray(['integration' => 'browser', 'auto_created' => true]);
    });
});

it('does not substitute another browser property when automatic creation is disabled or the configured id is foreign', function (): void {
    config([
        'signals.integrations.browser.enabled' => true,
        'signals.integrations.browser.tracked_property.auto_create' => false,
        'signals.integrations.browser.tracked_property.slug' => 'missing-browser',
    ]);

    $tenantProperty = TrackedProperty::query()->create([
        'name' => 'Tenant Browser',
        'slug' => 'missing-browser',
        'type' => 'website',
        'is_active' => true,
    ]);

    OwnerContext::withOwner(null, function () use ($tenantProperty): void {
        TrackedProperty::query()->create([
            'name' => 'Unrelated Browser',
            'slug' => 'unrelated-browser',
            'type' => 'website',
            'is_active' => true,
        ]);

        $resolver = app(BrowserPropertyResolver::class);

        expect($resolver->resolve())->toBeNull();

        config([
            'signals.integrations.browser.tracked_property.id' => $tenantProperty->id,
            'signals.integrations.browser.tracked_property.auto_create' => true,
        ]);

        expect($resolver->resolve())->toBeNull()
            ->and(TrackedProperty::query()->globalOnly()->where('slug', 'missing-browser')->exists())->toBeFalse();
    });
});
