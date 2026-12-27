<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Customers\Models\Customer;
use AIArmada\Tax\Actions\DeleteTaxClassesAction;
use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ExemptableEntityQuery;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('guards quiet tax rate and exemption writes', function (): void {
    config(['tax.owner.enabled' => true]);

    $owner = User::factory()->create();
    $other = User::factory()->create();

    $zone = OwnerContext::withOwner($owner, fn (): TaxZone => TaxZone::factory()->create());
    $rate = OwnerContext::withOwner($owner, fn (): TaxRate => TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'rate' => 600,
    ]));

    $rate->rate = 800;

    expect(fn () => OwnerContext::withOwner($other, fn () => $rate->saveQuietly()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($other, fn () => $rate->deleteQuietly()))
        ->toThrow(AuthorizationException::class);

    expect(TaxRate::query()->withoutOwnerScope()->whereKey($rate->getKey())->value('rate'))->toBe(600);

    $exemption = OwnerContext::withOwner($owner, fn (): TaxExemption => TaxExemption::create([
        'exemptable_id' => 'customer-owner',
        'exemptable_type' => 'App\\Models\\Customer',
        'reason' => 'Owned exemption',
        'status' => 'approved',
    ]));
    $exemption->reason = 'Changed';

    expect(fn () => OwnerContext::withOwner($other, fn () => $exemption->saveQuietly()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($other, fn () => $exemption->deleteQuietly()))
        ->toThrow(AuthorizationException::class)
        ->and(TaxExemption::query()->withoutOwnerScope()->whereKey($exemption->getKey())->exists())->toBeTrue();

    config(['tax.owner.enabled' => false]);
    $plainZone = TaxZone::factory()->create();

    expect(fn () => (new TaxRate([
        'zone_id' => $plainZone->id,
        'name' => 'Invalid quiet rate',
        'rate' => -1,
    ]))->saveQuietly())->toThrow(InvalidArgumentException::class);

    expect(fn () => (new TaxRate([
        'zone_id' => $plainZone->id,
        'name' => 'Invalid quiet window',
        'rate' => 600,
        'effective_from' => CarbonImmutable::parse('2026-02-01'),
        'effective_until' => CarbonImmutable::parse('2026-01-01'),
    ]))->saveQuietly())->toThrow(ValidationException::class);

    expect(fn () => (new TaxExemption([
        'exemptable_id' => 'customer-window',
        'exemptable_type' => 'App\\Models\\Customer',
        'reason' => 'Invalid quiet window',
        'starts_at' => CarbonImmutable::parse('2026-02-01'),
        'expires_at' => CarbonImmutable::parse('2026-01-01'),
    ]))->saveQuietly())->toThrow(ValidationException::class);
});

it('guards quiet tax class writes and deletes while reassigning rates', function (): void {
    config(['tax.owner.enabled' => false]);

    $class = TaxClass::query()->create(['name' => 'Quiet Class', 'slug' => 'quiet-class']);
    $class->slug = 'changed-slug';

    expect(fn () => $class->saveQuietly())->toThrow(ValidationException::class)
        ->and(fn () => TaxClass::query()->create([
            'name' => 'Duplicate Quiet',
            'slug' => 'quiet-class',
        ])->saveQuietly())->toThrow(ValidationException::class);

    $zone = TaxZone::factory()->create();
    $rate = TaxRate::factory()->create(['zone_id' => $zone->id, 'tax_class' => 'quiet-class']);

    expect($class->deleteQuietly())->toBeTrue()
        ->and(TaxClass::query()->whereKey($class->getKey())->exists())->toBeFalse()
        ->and($rate->fresh()?->tax_class)->toBe(TaxClass::DEFAULT_SLUG);

    config(['tax.owner.enabled' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $ownedClass = OwnerContext::withOwner($owner, fn (): TaxClass => TaxClass::query()->create([
        'name' => 'Owned Quiet Class',
        'slug' => 'owned-quiet-class',
    ]));

    expect(fn () => OwnerContext::withOwner($other, fn () => $ownedClass->deleteQuietly()))
        ->toThrow(AuthorizationException::class)
        ->and(TaxClass::query()->withoutOwnerScope()->whereKey($ownedClass->getKey())->exists())->toBeTrue();
});

it('evaluates exemption validity at the calculation instant', function (): void {
    config(['tax.owner.enabled' => false]);
    $zone = TaxZone::factory()->create();

    TaxRate::query()->create([
        'zone_id' => $zone->id,
        'name' => 'Standard',
        'rate' => 600,
        'tax_class' => 'standard',
        'is_active' => true,
    ]);
    TaxExemption::query()->create([
        'exemptable_id' => 'customer-time',
        'exemptable_type' => 'App\\Models\\Customer',
        'reason' => 'Timed exemption',
        'status' => 'approved',
        'starts_at' => CarbonImmutable::parse('2025-01-01T00:00:00Z'),
        'expires_at' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
    ]);

    $calculator = app(TaxCalculator::class);
    $baseContext = [
        'exemptable_id' => 'customer-time',
        'exemptable_type' => 'App\\Models\\Customer',
    ];

    $active = $calculator->calculateTax(10000, 'standard', $zone->id, [
        ...$baseContext,
        'calculated_at' => CarbonImmutable::parse('2025-06-01T00:00:00Z'),
    ]);
    $expired = $calculator->calculateTax(10000, 'standard', $zone->id, [
        ...$baseContext,
        'calculated_at' => CarbonImmutable::parse('2026-06-01T00:00:00Z'),
    ]);
    $activeWithoutZone = $calculator->calculateTax(10000, 'standard', null, [
        ...$baseContext,
        'calculated_at' => CarbonImmutable::parse('2025-06-01T00:00:00Z'),
    ]);

    expect($active->isExempt())->toBeTrue()
        ->and($active->taxAmount)->toBe(0)
        ->and($expired->isExempt())->toBeFalse()
        ->and($expired->taxAmount)->toBe(600)
        ->and($activeWithoutZone->isExempt())->toBeTrue();
});

it('validates exemptable references even when owner scoping is disabled', function (): void {
    config(['tax.owner.enabled' => false]);
    $class = TaxClass::query()->create(['name' => 'Valid Exemptable', 'slug' => 'valid-exemptable']);

    $exemption = TaxExemption::query()->create([
        'exemptable_id' => $class->getKey(),
        'exemptable_type' => TaxClass::class,
        'reason' => 'Valid reference',
    ]);

    expect($exemption->exemptable_id)->toBe($class->getKey());

    expect(fn () => TaxExemption::query()->create([
        'exemptable_id' => '550e8400-e29b-41d4-a716-446655440999',
        'exemptable_type' => TaxClass::class,
        'reason' => 'Missing reference',
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => TaxExemption::query()->create([
        'exemptable_id' => 'missing',
        'exemptable_type' => 'not-a-model',
        'reason' => 'Invalid type',
    ]))->toThrow(InvalidArgumentException::class);
});

it('deletes owner-tagged tax classes and handles uppercase UUIDs when scoping is disabled', function (): void {
    config(['tax.owner.enabled' => true]);
    $owner = User::factory()->create();
    $zone = OwnerContext::withOwner($owner, fn (): TaxZone => TaxZone::factory()->create());
    $class = OwnerContext::withOwner($owner, fn (): TaxClass => TaxClass::query()->create([
        'name' => 'Owner Tagged Class',
        'slug' => 'owner-tagged-class',
    ]));
    $rate = OwnerContext::withOwner($owner, fn (): TaxRate => TaxRate::factory()->create([
        'zone_id' => $zone->id,
        'tax_class' => 'owner-tagged-class',
    ]));

    config(['tax.owner.enabled' => false]);

    expect(fn () => app(DeleteTaxClassesAction::class)->execute(['not-a-uuid']))
        ->toThrow(AuthorizationException::class);

    app(DeleteTaxClassesAction::class)->execute([mb_strtoupper($class->id)]);

    expect(TaxClass::query()->withoutOwnerScope()->whereKey($class->getKey())->exists())->toBeFalse()
        ->and(TaxRate::query()->withoutOwnerScope()->whereKey($rate->getKey())->value('tax_class'))
        ->toBe(TaxClass::DEFAULT_SLUG);
});

it('accepts class names for morph-mapped exemptable identities', function (): void {
    $originalMorphMap = Relation::morphMap();
    Relation::morphMap(['customer_audit' => User::class], false);

    try {
        config(['tax.owner.enabled' => false]);
        $user = User::factory()->create();
        $zone = TaxZone::factory()->create();
        TaxRate::query()->create([
            'zone_id' => $zone->id,
            'name' => 'Morph Standard',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);
        TaxExemption::query()->create([
            'exemptable_id' => $user->getKey(),
            'exemptable_type' => 'customer_audit',
            'reason' => 'Morph exempt',
            'status' => 'approved',
        ]);

        $result = app(TaxCalculator::class)->calculateTax(10000, 'standard', $zone->id, [
            'exemptable' => $user,
            'exemptable_type' => User::class,
        ]);

        expect($result->isExempt())->toBeTrue()
            ->and($result->exemptionReason)->toBe('Morph exempt');
    } finally {
        Relation::morphMap($originalMorphMap, false);
    }
});

it('labels customers from eager-loaded contact methods without extra queries', function (): void {
    $customer = new Customer([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
    ]);
    $customer->setRelation('contactMethods', new Collection([
        new ContactMethod([
            'type' => 'email',
            'normalized_value' => 'secondary@example.com',
            'is_primary' => false,
            'sort_order' => 1,
        ]),
        new ContactMethod([
            'type' => 'email',
            'normalized_value' => 'jane@example.com',
            'is_primary' => true,
            'sort_order' => 2,
        ]),
    ]));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $label = ExemptableEntityQuery::label($customer);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($label)->toBe('Jane Doe (jane@example.com)')
        ->and($queries)->toBeEmpty()
        ->and(ExemptableEntityQuery::scope(Customer::query())->getEagerLoads())->toHaveKey('contactMethods');
});

it('clears zone resolver caches on quiet saves and area coverage changes', function (): void {
    config(['tax.owner.enabled' => false]);
    $clears = 0;
    $resolver = Mockery::mock(TaxZoneResolverInterface::class, TaxZoneResolverCacheInterface::class);
    $resolver->shouldReceive('clearCache')->andReturnUsing(function () use (&$clears): void {
        $clears++;
    });
    app()->instance(TaxZoneResolverInterface::class, $resolver);

    $zone = TaxZone::factory()->make([
        'code' => 'QUIET-CACHE-ZONE',
        'country_id' => TaxGeography::country('MY')->id,
    ]);
    $clears = 0;

    expect($zone->saveQuietly())->toBeTrue()
        ->and($clears)->toBe(1);

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $clears = 0;
    $zone->areas()->attach($area->id);

    expect($clears)->toBe(1);

    $clears = 0;
    $pivot = $zone->areas()->newExistingPivot([
        'tax_zone_id' => $zone->id,
        'address_area_id' => $area->id,
    ]);
    $pivot->delete();

    expect($clears)->toBe(1);

    Mockery::close();
});

it('reports the selected additive zone on stacked exempt results', function (): void {
    config(['tax.owner.enabled' => false]);
    $countryId = TaxGeography::country('MY')->id;
    $stateId = TaxGeography::state('MY', '10')->id;

    $base = TaxZone::factory()->create([
        'code' => 'AUDIT-BASE-ZONE',
        'country_id' => $countryId,
        'is_additive' => false,
    ]);
    $additive = TaxZone::factory()->create([
        'code' => 'AUDIT-ADDITIVE-ZONE',
        'country_id' => $countryId,
        'state_id' => $stateId,
        'jurisdiction_level' => 'state',
        'is_additive' => true,
    ]);

    app()->instance(TaxJurisdictionPolicyInterface::class, new class($additive->id) implements TaxJurisdictionPolicyInterface
    {
        public function __construct(private string $selectedId) {}

        public function select(array $candidates, string $taxClass, array $context): array
        {
            return [$this->selectedId];
        }
    });

    TaxExemption::query()->create([
        'exemptable_id' => 'customer-stacked',
        'exemptable_type' => 'App\\Models\\Customer',
        'reason' => 'Stacked exempt',
        'status' => 'approved',
    ]);

    $result = app(TaxCalculator::class)->calculateTax(10000, 'standard', null, [
        'shipping_address' => [
            'country' => 'MY',
            'state' => 'Selangor',
            'postcode' => '43000',
        ],
        'exemptable_id' => 'customer-stacked',
        'exemptable_type' => 'App\\Models\\Customer',
    ]);

    expect($result->isExempt())->toBeTrue()
        ->and($result->zoneId)->toBe($additive->id)
        ->and($result->zoneId)->not->toBe($base->id);
});
