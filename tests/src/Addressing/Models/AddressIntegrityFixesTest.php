<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\ResolutionGapReporter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Features\ResolutionGaps\Models\ResolutionGap;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('does not link an ambiguous city name when no state is given', function (): void {
    $country = AddressCountry::query()->create(['iso2' => 'ZZ', 'name' => 'Zedland']);
    $north = State::query()->create(['country_id' => $country->id, 'name' => 'North', 'code' => 'N']);
    $south = State::query()->create(['country_id' => $country->id, 'name' => 'South', 'code' => 'S']);

    City::query()->create(['country_id' => $country->id, 'state_id' => $north->id, 'name' => 'Springfield']);
    $southCity = City::query()->create(['country_id' => $country->id, 'state_id' => $south->id, 'name' => 'Springfield']);

    $ambiguous = Address::query()->create([
        'line1' => '1 Main St',
        'city' => 'Springfield',
        'country_code' => 'ZZ',
    ])->fresh();

    expect($ambiguous->city_id)->toBeNull()
        ->and($ambiguous->city)->toBe('Springfield');

    $scoped = Address::query()->create([
        'line1' => '2 Main St',
        'city' => 'Springfield',
        'state' => 'South',
        'country_code' => 'ZZ',
    ])->fresh();

    expect($scoped->city_id)->toBe($southCity->id);
});

it('restricts deleting a referenced country and detaches links otherwise', function (): void {
    $referenced = AddressCountry::query()->create(['iso2' => 'ZZ', 'name' => 'Zedland']);
    State::query()->create(['country_id' => $referenced->id, 'name' => 'North', 'code' => 'N']);

    expect(fn (): ?bool => $referenced->delete())->toThrow(DomainException::class);

    $free = AddressCountry::query()->create(['iso2' => 'ZY', 'name' => 'Freeland']);

    expect($free->delete())->toBeTrue()
        ->and(AddressCountry::query()->whereKey($free->id)->exists())->toBeFalse();
});

it('rejects duplicate addressable pivots and second primaries at the database', function (): void {
    $host = Address::query()->create(['line1' => 'Host', 'country_code' => 'MY']);
    $address = Address::query()->create(['line1' => 'One', 'country_code' => 'MY']);
    $other = Address::query()->create(['line1' => 'Two', 'country_code' => 'MY']);

    $attributes = [
        'address_id' => $address->id,
        'addressable_type' => $host->getMorphClass(),
        'addressable_id' => $host->getKey(),
        'type' => 'shipping',
        'is_primary' => true,
    ];

    Addressable::query()->create($attributes);

    expect(fn (): mixed => DB::transaction(fn () => Addressable::query()->create([...$attributes, 'is_primary' => false])))
        ->toThrow(UniqueConstraintViolationException::class, 'addrbl_link_unique');

    expect(fn (): mixed => DB::transaction(fn () => Addressable::query()->create([
        ...$attributes,
        'address_id' => $other->id,
    ])))->toThrow(UniqueConstraintViolationException::class, 'addrbl_single_primary_unique');

    $secondary = Addressable::query()->create([
        ...$attributes,
        'address_id' => $other->id,
        'is_primary' => false,
    ]);

    expect($secondary->is_primary)->toBeFalse()
        ->and(Addressable::query()->where('addressable_id', $host->getKey())->count())->toBe(2);
});

it('dedupes global resolution gaps through the dedupe hash', function (): void {
    $action = app(ResolutionGapReporter::class);

    OwnerContext::withOwner(null, function () use ($action): void {
        $action->report('search', 'MY', 'area', 'Nowhere Town');
        $action->report('search', 'MY', 'area', 'Nowhere Town');
    });

    $gaps = OwnerContext::withOwner(
        null,
        fn (): mixed => ResolutionGap::query()->where('normalized', 'nowhere town')->get(),
    );

    expect($gaps)->toHaveCount(1)
        ->and($gaps->first()->hits)->toBe(2)
        ->and($gaps->first()->dedupe_hash)->not->toBe('');
});

it('creates functional lower indexes for name lookups', function (): void {
    $index = DB::selectOne(
        'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?',
        ['countries_name_lower_index'],
    );

    expect(mb_strtolower((string) $index?->indexdef))->toContain('lower(');
});

it('no longer persists dropped address columns', function (): void {
    $table = AddressingTableResolver::resolve('addresses');

    expect(Schema::hasColumn($table, 'validation_status'))->toBeFalse()
        ->and(Schema::hasColumn($table, 'validated_at'))->toBeFalse()
        ->and(Schema::hasColumn($table, 'building_name'))->toBeFalse()
        ->and(Schema::hasColumn($table, 'raw_address'))->toBeFalse()
        ->and(Schema::hasColumn($table, 'geohash'))->toBeFalse();
});

it('creates addresses and reference rows through factories', function (): void {
    expect(Address::factory()->create())->toBeInstanceOf(Address::class)
        ->and(AddressCountry::factory()->create())->toBeInstanceOf(AddressCountry::class)
        ->and(State::factory()->create())->toBeInstanceOf(State::class)
        ->and(City::factory()->create())->toBeInstanceOf(City::class);
});
