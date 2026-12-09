<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\AddressAreaSearch;
use AIArmada\Addressing\Data\AddressAreaMatchData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaName;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRole;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\PostalCodes\Models\PostalCode;
use AIArmada\Addressing\Geography\Argentina\ArgentinaGeographyProvider;

beforeEach(function (): void {
    $country = AddressCountry::query()->create(['iso2' => 'MY', 'name' => 'Malaysia']);

    $kl = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'type' => 'wilayah_persekutuan',
        'level' => 1,
        'name' => 'Wilayah Persekutuan Kuala Lumpur',
        'slug' => 'wilayah-persekutuan-kuala-lumpur',
        'source' => 'test-fixture',
        'source_id' => 'fixture:kl',
        'is_active' => true,
    ]);
    AddressAreaName::query()->create([
        'address_area_id' => $kl->getKey(),
        'name' => 'KL',
        'source' => 'test-fixture',
        'name_type' => 'abbreviation',
        'is_preferred' => false,
    ]);

    $wangsa = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'parent_id' => $kl->getKey(),
        'type' => 'locality',
        'level' => 2,
        'name' => 'Wangsa Maju',
        'slug' => 'wangsa-maju',
        'source' => 'test-fixture',
        'source_id' => 'fixture:wangsa-maju',
        'is_active' => true,
    ]);
    AddressAreaRole::query()->create([
        'address_area_id' => $wangsa->getKey(),
        'role' => 'postal_locality',
        'source' => 'test-fixture',
        'country_code' => 'MY',
        'is_primary' => true,
    ]);
    AddressAreaRelationship::query()->create([
        'parent_address_area_id' => $kl->getKey(),
        'child_address_area_id' => $wangsa->getKey(),
        'relationship_type' => 'contains',
        'hierarchy_type' => 'postal',
        'source' => 'test-fixture',
    ]);

    $johor = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'type' => 'state',
        'level' => 1,
        'name' => 'Johor',
        'slug' => 'johor',
        'source' => 'test-fixture',
        'source_id' => 'fixture:johor',
        'is_active' => true,
    ]);
    $jb = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'parent_id' => $johor->getKey(),
        'type' => 'district',
        'level' => 2,
        'name' => 'Johor Bahru',
        'slug' => 'johor-bahru',
        'source' => 'test-fixture',
        'source_id' => 'fixture:johor-bahru',
        'is_active' => true,
    ]);
    AddressAreaRelationship::query()->create([
        'parent_address_area_id' => $johor->getKey(),
        'child_address_area_id' => $jb->getKey(),
        'relationship_type' => 'contains',
        'hierarchy_type' => 'administrative',
        'source' => 'test-fixture',
    ]);
});

it('searches localities by name and role', function (): void {
    $results = app(AddressAreaSearch::class)->execute(
        query: 'Wangsa',
        countryCode: 'MY',
        role: 'postal_locality',
    );

    expect(array_column($results, 'name'))->toContain('Wangsa Maju')
        ->and(AddressAreaRole::query()->where('address_area_id', $results[0]->id)->where('role', 'postal_locality')->exists())->toBeTrue();
});

it('searches area aliases', function (): void {
    $results = app(AddressAreaSearch::class)->execute(query: 'KL', countryCode: 'MY');

    expect($results)->toHaveCount(1)
        ->and($results[0]->name)->toBe('Wilayah Persekutuan Kuala Lumpur');
});

it('finds localities under a postal parent', function (): void {
    $kl = AddressArea::query()->where('name', 'Wilayah Persekutuan Kuala Lumpur')->firstOrFail();

    $results = app(AddressAreaSearch::class)->execute(
        query: 'Wangsa',
        countryCode: 'MY',
        parentId: $kl->getKey(),
        hierarchyType: 'postal',
    );

    expect(array_column($results, 'name'))->toContain('Wangsa Maju');
});

it('keeps administrative relationships separate from postal relationships', function (): void {
    $district = AddressArea::query()
        ->where('country_code', 'MY')
        ->where('type', 'district')
        ->firstOrFail();

    $results = app(AddressAreaSearch::class)->execute(
        query: $district->name,
        countryCode: 'MY',
        hierarchyType: 'administrative',
    );

    expect($district->ancestors()->wherePivot('hierarchy_type', 'administrative')->exists())->toBeTrue()
        ->and(array_column($results, 'id'))->toContain($district->getKey());
});

it('excludes other-hierarchy branches but keeps root areas', function (): void {
    $admin = app(AddressAreaSearch::class)->execute(
        query: 'Wangsa',
        countryCode: 'MY',
        hierarchyType: 'administrative',
    );

    $roots = app(AddressAreaSearch::class)->execute(
        query: 'Kuala Lumpur',
        countryCode: 'MY',
        hierarchyType: 'administrative',
    );

    expect(array_column($admin, 'name'))->not->toContain('Wangsa Maju')
        ->and(array_column($roots, 'name'))->toContain('Wilayah Persekutuan Kuala Lumpur');
});

it('does not cross hierarchy branches when filtering by parent', function (): void {
    $state = AddressArea::query()
        ->where('country_code', 'MY')
        ->where('type', 'state')
        ->where('name', 'Johor')
        ->firstOrFail();

    $results = app(AddressAreaSearch::class)->execute(
        query: 'Johor Bahru',
        countryCode: 'MY',
        parentId: $state->getKey(),
        hierarchyType: 'postal',
    );

    $unfiltered = app(AddressAreaSearch::class)->execute(
        query: 'Johor Bahru',
        countryCode: 'MY',
    );

    expect(array_column($results, 'name'))->not->toContain('Johor Bahru')
        ->and(array_column($unfiltered, 'name'))->toContain('Johor Bahru');
});

it('finds a cross-boundary area under either administrative parent', function (): void {
    $country = AddressCountry::query()->where('iso2', 'MY')->firstOrFail();
    $firstParent = AddressArea::query()->where('source_id', 'fixture:johor')->firstOrFail();
    $secondParent = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'type' => 'state',
        'level' => 1,
        'name' => 'Second State',
        'slug' => 'second-state',
        'source' => 'test-fixture',
        'source_id' => 'fixture:second-state',
        'is_active' => true,
    ]);
    $child = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'MY',
        'parent_id' => $firstParent->getKey(),
        'type' => 'mukim',
        'level' => 3,
        'name' => 'Split Mukim',
        'slug' => 'split-mukim',
        'source' => 'test-fixture',
        'source_id' => 'fixture:split-mukim',
        'is_active' => true,
    ]);

    foreach ([$firstParent, $secondParent] as $parent) {
        AddressAreaRelationship::query()->create([
            'parent_address_area_id' => $parent->getKey(),
            'child_address_area_id' => $child->getKey(),
            'relationship_type' => 'contains',
            'hierarchy_type' => 'administrative',
            'source' => 'test-fixture',
        ]);
    }

    $underFirst = app(AddressAreaSearch::class)->execute(
        query: 'Split Mukim',
        countryCode: 'MY',
        parentId: $firstParent->getKey(),
        hierarchyType: 'administrative',
    );
    $underSecond = app(AddressAreaSearch::class)->execute(
        query: 'Split Mukim',
        countryCode: 'MY',
        parentId: $secondParent->getKey(),
        hierarchyType: 'administrative',
    );

    expect(array_column($underFirst, 'name'))->toContain('Split Mukim')
        ->and(array_column($underSecond, 'name'))->toContain('Split Mukim');
});

it('resolves full Argentine CPA codes through their base code', function (): void {
    config()->set('addressing.geography.providers', [ArgentinaGeographyProvider::class]);

    $country = AddressCountry::query()->create(['iso2' => 'AR', 'name' => 'Argentina']);

    $comuna = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'AR',
        'type' => 'commune',
        'level' => 2,
        'name' => 'Comuna 10',
        'slug' => 'comuna-10',
        'source' => 'test-fixture',
        'source_id' => 'fixture:comuna-10',
        'is_active' => true,
    ]);
    $caba = PostalCode::query()->create(['country_code' => 'AR', 'code' => 'C1406', 'is_active' => true]);
    $comuna->postalCodes()->attach($caba->getKey(), [
        'source' => 'test-fixture',
        'source_id' => 'C1406:fixture',
        'relationship_type' => 'served_by',
        'is_primary' => true,
    ]);

    $department = AddressArea::query()->create([
        'country_id' => $country->id,
        'country_code' => 'AR',
        'type' => 'department',
        'level' => 2,
        'name' => 'Rosario',
        'slug' => 'rosario',
        'source' => 'test-fixture',
        'source_id' => 'fixture:rosario',
        'is_active' => true,
    ]);
    $interior = PostalCode::query()->create(['country_code' => 'AR', 'code' => '4419', 'is_active' => true]);
    $department->postalCodes()->attach($interior->getKey(), [
        'source' => 'test-fixture',
        'source_id' => '4419:fixture',
        'relationship_type' => 'served_by',
        'is_primary' => true,
    ]);

    $action = app(AddressAreaSearch::class);

    expect(array_column($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'C1406DOB'), 'name'))
        ->toContain('Comuna 10')
        ->and(array_column($action->execute(query: 'Rosario', countryCode: 'AR', postalCode: 'N4419ABC'), 'name'))
        ->toContain('Rosario')
        ->and(array_column($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'c1406dob'), 'name'))
        ->toContain('Comuna 10')
        ->and(array_column($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'C1406'), 'name'))
        ->toContain('Comuna 10');

    config()->set('addressing.geography.providers', []);

    expect($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'C1406DOB'))->toBeEmpty()
        ->and(array_column($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'C1406'), 'name'))
        ->toContain('Comuna 10');

    config()->set('addressing.geography.providers', [ArgentinaGeographyProvider::class]);

    expect(array_column($action->execute(query: 'Comuna 10', countryCode: 'AR', postalCode: 'C1406DOB'), 'name'))
        ->toContain('Comuna 10');
});

it('respects the configured area subclass and its global scopes', function (): void {
    $scopedArea = new class extends AddressArea
    {
        protected static function booted(): void
        {
            parent::booted();

            static::addGlobalScope('test-hide-district', fn ($query) => $query->where('name', '!=', 'Johor Bahru'));
        }
    };

    config()->set('addressing.models.area', $scopedArea::class);

    $results = app(AddressAreaSearch::class)->execute(query: 'Johor', countryCode: 'MY');

    expect(array_column($results, 'name'))->toContain('Johor')
        ->not->toContain('Johor Bahru')
        ->and($results[0])->toBeInstanceOf(AddressAreaMatchData::class);
});
