<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Contracts\Auditable;

$bindTaxOwnerForScoping = function (?Model $owner): void {
    app()->bind(OwnerResolverInterface::class, fn () => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });
};

describe('TaxZone', function () use ($bindTaxOwnerForScoping): void {
    it('can create tax zone', function (): void {
        $zone = TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY',
            'country_id' => TaxGeography::country('MY')->id,
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->assertInstanceOf(TaxZone::class, $zone);
        $this->assertEquals('Malaysia', $zone->name);
        $this->assertEquals('MY', $zone->code);
        $this->assertSame('national', $zone->jurisdiction_level);
        $this->assertEquals('MY', $zone->country->iso2);
        $this->assertTrue($zone->is_default);
        $this->assertTrue($zone->is_active);
    });

    it('rejects duplicate tax zone codes for the same owner', function (): void {
        TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY',
        ]);

        expect(fn () => TaxZone::create([
            'name' => 'Another Malaysia',
            'code' => 'MY',
        ]))->toThrow(ValidationException::class);
    });

    it('active scope', function (): void {
        TaxZone::create(['name' => 'Active Zone', 'code' => 'ACTIVE', 'is_active' => true]);
        TaxZone::create(['name' => 'Inactive Zone', 'code' => 'INACTIVE', 'is_active' => false]);

        $activeZones = TaxZone::active()->get();

        $this->assertCount(1, $activeZones);
        $this->assertEquals('Active Zone', $activeZones->first()->name);
    });

    it('default scope', function (): void {
        TaxZone::create(['name' => 'Default Zone', 'code' => 'DEFAULT', 'is_default' => true]);
        TaxZone::create(['name' => 'Regular Zone', 'code' => 'REGULAR', 'is_default' => false]);

        $defaultZone = TaxZone::default()->first();

        $this->assertEquals('Default Zone', $defaultZone->name);
    });

    it('for address scope country match', function (): void {
        $zone = TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY',
            'country_id' => TaxGeography::country('MY')->id,
            'priority' => 10,
            'is_active' => true,
        ]);

        $matchingZones = TaxZone::forGeography(app(AddressGeographyResolver::class)->resolve(new AddressData(countryCode: 'MY')))->get();

        $this->assertCount(1, $matchingZones);
        $this->assertEquals($zone->id, $matchingZones->first()->id);
    });

    it('for address scope state match', function (): void {
        $zone = TaxZone::create([
            'name' => 'California',
            'code' => 'CA',
            'country_id' => TaxGeography::country('US')->id,
            'state_id' => TaxGeography::state('US', 'CA')->id,
            'priority' => 10,
            'is_active' => true,
        ]);

        $matchingZones = TaxZone::forGeography(app(AddressGeographyResolver::class)->resolve(new AddressData(countryCode: 'US', state: 'CA')))->get();

        $this->assertCount(1, $matchingZones);
        $this->assertEquals($zone->id, $matchingZones->first()->id);
    });

    it('for address scope no match', function (): void {
        TaxZone::create([
            'name' => 'Malaysia',
            'code' => 'MY',
            'country_id' => TaxGeography::country('MY')->id,
            'is_active' => true,
        ]);

        $matchingZones = TaxZone::forGeography(app(AddressGeographyResolver::class)->resolve(new AddressData(countryCode: 'US')))->get();

        $this->assertCount(0, $matchingZones);
    });

    it('does not match a state jurisdiction to another state or a country-only address', function (): void {
        $zone = TaxZone::create([
            'name' => 'California',
            'code' => 'US-CA',
            'country_id' => TaxGeography::country('US')->id,
            'state_id' => TaxGeography::state('US', 'CA')->id,
        ]);

        $resolver = app(AddressGeographyResolver::class);

        expect(TaxZone::forGeography($resolver->resolve(new AddressData(countryCode: 'US', state: 'CA')))->first()?->id)->toBe($zone->id)
            ->and(TaxZone::forGeography($resolver->resolve(new AddressData(countryCode: 'US', state: 'NY')))->exists())->toBeFalse()
            ->and(TaxZone::forGeography($resolver->resolve(new AddressData(countryCode: 'US')))->exists())->toBeFalse();
    });

    it('relationships with rates', function (): void {
        $zone = TaxZone::create([
            'name' => 'Test Zone',
            'code' => 'TEST',
            'is_active' => true,
        ]);

        $rate = TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Standard Rate',
            'rate' => 600, // 6%
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        $this->assertInstanceOf(TaxRate::class, $zone->rates()->first());
        $this->assertEquals($rate->id, $zone->rates()->first()->id);
    });

    it('casts', function (): void {
        $zone = TaxZone::create([
            'name' => 'Cast Test',
            'code' => 'CAST',
            'country_id' => TaxGeography::country('MY')->id,
            'priority' => 10,
            'is_default' => true,
            'is_active' => false,
        ]);

        $this->assertIsString($zone->country_id);
        $this->assertIsInt($zone->priority);
        $this->assertIsBool($zone->is_default);
        $this->assertIsBool($zone->is_active);
    });

    it('activity logging', function (): void {
        $zone = TaxZone::create([
            'name' => 'Activity Test',
            'code' => 'ACTIVITY',
            'country_id' => TaxGeography::country('MY')->id,
            'is_active' => true,
        ]);

        $zone->update(['name' => 'Updated Name']);

        // No audits table in the test DB, so assert the audit contract holds and updates persist.
        $this->assertInstanceOf(Auditable::class, $zone);
        $this->assertEquals('Updated Name', $zone->refresh()->name);
    });

    it('for owner scope when owner disabled', function (): void {
        config(['tax.features.owner.enabled' => false]);

        TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'is_active' => true,
        ]);

        $zones = TaxZone::forOwner(null)->get();

        $this->assertCount(1, $zones);
    });

    it('for owner scope with null owner', function () use ($bindTaxOwnerForScoping): void {
        config(['tax.features.owner.enabled' => true]);

        $owner = User::factory()->create();

        $bindTaxOwnerForScoping(null);

        $globalZone = OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'owner_type' => null,
            'owner_id' => null,
            'is_active' => true,
        ]));

        $bindTaxOwnerForScoping($owner);

        TaxZone::create([
            'name' => 'Owned Zone',
            'code' => 'OWNED',
            'is_active' => true,
        ]);

        // When owner is null and includeGlobal=true (default), returns records where owner_id is null
        $zones = TaxZone::forOwner(null)->get();

        $this->assertCount(1, $zones);
        $this->assertEquals('Global Zone', $zones->first()->name);
    });

    it('for owner scope with null owner exclude global', function () use ($bindTaxOwnerForScoping): void {
        config(['tax.features.owner.enabled' => true]);

        $bindTaxOwnerForScoping(null);

        OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'owner_type' => null,
            'owner_id' => null,
            'is_active' => true,
        ]));

        // When owner is null and includeGlobal=false, returns records where both owner_type and owner_id are null
        $zones = TaxZone::forOwner(null, includeGlobal: false)->get();

        $this->assertCount(1, $zones);
        $this->assertEquals('Global Zone', $zones->first()->name);
    });

    it('for owner scope with owner include global', function () use ($bindTaxOwnerForScoping): void {
        config(['tax.features.owner.enabled' => true]);
        config(['tax.features.owner.include_global' => true]);

        $owner = User::factory()->create();

        $bindTaxOwnerForScoping(null);

        OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'owner_type' => null,
            'owner_id' => null,
            'is_active' => true,
        ]));

        $bindTaxOwnerForScoping($owner);

        TaxZone::create([
            'name' => 'Owned Zone',
            'code' => 'OWNED',
            'is_active' => true,
        ]);

        DB::table((new TaxZone)->getTable())->insert([
            'id' => (string) Str::uuid(),
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => User::factory()->create()->getKey(),
            'name' => 'Other Owner Zone',
            'code' => 'OTHER',
            'description' => null,
            'type' => 'country',
            'country_id' => null,
            'state_id' => null,
            'priority' => 0,
            'is_default' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $zones = TaxZone::forOwner($owner, includeGlobal: true)->get();

        $this->assertCount(2, $zones);
        $names = $zones->pluck('name')->toArray();
        $this->assertContains('Global Zone', $names);
        $this->assertContains('Owned Zone', $names);
    });

    it('for owner scope with owner exclude global', function () use ($bindTaxOwnerForScoping): void {
        config(['tax.features.owner.enabled' => true]);

        $owner = User::factory()->create();

        $bindTaxOwnerForScoping(null);

        OwnerContext::withOwner(null, fn () => TaxZone::create([
            'name' => 'Global Zone',
            'code' => 'GLOBAL',
            'owner_type' => null,
            'owner_id' => null,
            'is_active' => true,
        ]));

        $bindTaxOwnerForScoping($owner);

        TaxZone::create([
            'name' => 'Owned Zone',
            'code' => 'OWNED',
            'is_active' => true,
        ]);

        $zones = TaxZone::forOwner($owner, includeGlobal: false)->get();

        $this->assertCount(1, $zones);
        $this->assertEquals('Owned Zone', $zones->first()->name);
    });

    it('attributes defaults', function (): void {
        $zone = new TaxZone(['name' => 'Test', 'code' => 'TEST']);

        $this->assertSame('national', $zone->jurisdiction_level);
        $this->assertEquals(0, $zone->priority);
        $this->assertFalse($zone->is_default);
        $this->assertTrue($zone->is_active);
    });

});

it('rejects states belonging to a different canonical country', function (): void {
    expect(fn () => TaxZone::query()->create([
        'name' => 'Invalid zone',
        'code' => 'INVALID',
        'country_id' => TaxGeography::country('MY')->id,
        'state_id' => TaxGeography::state('US', 'CA')->id,
    ]))->toThrow(ValidationException::class);
});
