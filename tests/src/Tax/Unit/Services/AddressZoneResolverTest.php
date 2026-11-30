<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Exceptions\TaxZoneNotFoundException;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\ZoneResolver\AddressZoneResolver;
use AIArmada\Tax\Services\ZoneResolver\CompositeZoneResolver;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Support\Facades\DB;

describe('AddressZoneResolver', function (): void {
    it('caches missing addresses for the request', function (): void {
        $resolver = new AddressZoneResolver;
        $context = [
            'shipping_address' => [
                'country' => 'MY',
                'state' => 'Selangor',
                'postcode' => '43000',
            ],
        ];

        DB::enableQueryLog();
        DB::flushQueryLog();

        expect($resolver->resolve(null, $context))->toBeNull();
        expect(DB::getQueryLog())->not->toBeEmpty();

        DB::flushQueryLog();

        expect($resolver->resolve(null, $context))->toBeNull();
        expect(DB::getQueryLog())->toBeEmpty();

        DB::disableQueryLog();
    });

    it('invalidates the cache when a tax zone changes', function (): void {
        $resolver = app(TaxZoneResolverInterface::class);
        $context = [
            'shipping_address' => [
                'country' => 'MY',
                'state' => 'Selangor',
                'postcode' => '43000',
            ],
        ];

        DB::enableQueryLog();
        DB::flushQueryLog();

        expect(fn () => $resolver->resolve(null, $context))->toThrow(TaxZoneNotFoundException::class);

        $zone = TaxZone::create([
            'name' => 'Selangor',
            'code' => 'MY-SELANGOR-CACHE',
            'country_id' => TaxGeography::country('MY')->id,
            'state_id' => TaxGeography::state('MY', '10')->id,
            'is_active' => true,
        ]);

        DB::flushQueryLog();

        expect($resolver->resolve(null, $context)?->is($zone))->toBeTrue();
        expect(DB::getQueryLog())->not->toBeEmpty();

        DB::flushQueryLog();

        expect($resolver->resolve(null, $context)?->is($zone))->toBeTrue();
        expect(DB::getQueryLog())->toBeEmpty();

        $zone->update(['is_active' => false]);
        DB::flushQueryLog();

        expect(fn () => $resolver->resolve(null, $context))->toThrow(TaxZoneNotFoundException::class);
        expect(DB::getQueryLog())->not->toBeEmpty();

        $zone->update(['is_active' => true]);
        DB::flushQueryLog();

        expect($resolver->resolve(null, $context)?->is($zone))->toBeTrue();
        expect(DB::getQueryLog())->not->toBeEmpty();

        $zone->delete();
        DB::flushQueryLog();

        expect(fn () => $resolver->resolve(null, $context))->toThrow(TaxZoneNotFoundException::class);
        expect(DB::getQueryLog())->not->toBeEmpty();

        DB::disableQueryLog();
    });

    it('does not select a restricted zone when address fields are missing', function (): void {
        $country = TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY-COUNTRY-FALLBACK',
            'country_id' => TaxGeography::country('MY')->id,
            'priority' => 1,
            'is_active' => true,
        ]);

        $state = TaxZone::create([
            'name' => 'Selangor',
            'code' => 'MY-STATE-RESTRICTED',
            'country_id' => TaxGeography::country('MY')->id,
            'state_id' => TaxGeography::state('MY', '10')->id,
            'priority' => 10,
            'is_active' => true,
        ]);

        $resolver = app(TaxZoneResolverInterface::class);

        expect($resolver->resolve(null, ['address' => ['country' => 'MY']])?->is($country))->toBeTrue()
            ->and($resolver->resolve(null, ['address' => ['country' => 'MY', 'state' => 'Selangor']])?->is($state))->toBeTrue()
            ->and($resolver->resolve(null, ['address' => ['country' => 'MY', 'state' => 'Selangor', 'postcode' => '43000']])?->is($state))->toBeTrue();
    });

    it('does not infer a country from an incomplete address', function (): void {
        TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY-INCOMPLETE',
            'country_id' => TaxGeography::country('MY')->id,
            'is_active' => true,
        ]);

        $resolver = app(TaxZoneResolverInterface::class);

        expect($resolver->resolve(null, ['address' => ['postcode' => '43000']]))->toBeNull()
            ->and($resolver->resolve(null, ['address' => ['country' => ['MY']]]))->toBeNull();
    });

    it('keeps cached resolutions isolated by owner', function (): void {
        config()->set('tax.features.owner.enabled', true);
        config()->set('tax.features.owner.include_global', false);

        $ownerA = User::query()->create([
            'name' => 'Tax Cache Owner A',
            'email' => 'tax-cache-owner-a@example.com',
            'password' => 'secret',
        ]);

        $ownerB = User::query()->create([
            'name' => 'Tax Cache Owner B',
            'email' => 'tax-cache-owner-b@example.com',
            'password' => 'secret',
        ]);

        $zoneA = OwnerContext::withOwner($ownerA, fn (): TaxZone => TaxZone::create([
            'name' => 'Owner A Malaysia',
            'code' => 'MY-CACHE-A',
            'country_id' => TaxGeography::country('MY')->id,
            'is_active' => true,
        ]));

        $zoneB = OwnerContext::withOwner($ownerB, fn (): TaxZone => TaxZone::create([
            'name' => 'Owner B Malaysia',
            'code' => 'MY-CACHE-B',
            'country_id' => TaxGeography::country('MY')->id,
            'is_active' => true,
        ]));

        $resolver = app(TaxZoneResolverInterface::class);
        $address = ['country' => 'MY'];

        $resolvedA = $resolver->resolve(null, [
            'owner' => $ownerA,
            'shipping_address' => $address,
        ]);
        $resolvedB = $resolver->resolve(null, [
            'owner' => $ownerB,
            'shipping_address' => $address,
        ]);

        expect($resolvedA?->is($zoneA))->toBeTrue()
            ->and($resolvedB?->is($zoneB))->toBeTrue();
    });

    it('bounds the in-memory resolved zone cache for long-lived workers', function (): void {
        $resolver = new AddressZoneResolver;

        for ($index = 1; $index <= 550; $index++) {
            $resolver->resolve(null, [
                'shipping_address' => [
                    'country' => 'MY',
                    'postcode' => 'P' . $index,
                ],
            ]);
        }

        $property = new ReflectionProperty($resolver, 'resolvedZones');

        expect(count($property->getValue($resolver)))->toBeLessThanOrEqual(500);
    });
});

it('uses the configured resolver priority when reporting an unmatched address', function (): void {
    $resolver = new CompositeZoneResolver([new AddressZoneResolver(addressPriority: 'billing')]);

    try {
        $resolver->resolve(null, ['shipping_address' => ['country' => 'MY'], 'billing_address' => ['country' => 'US']]);
        test()->fail('Expected an unmatched billing address.');
    } catch (TaxZoneNotFoundException $exception) {
        expect($exception->getMessage())->toContain('US');
    }
});
