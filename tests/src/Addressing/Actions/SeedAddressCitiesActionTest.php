<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\CityDatasetSeeder;
use AIArmada\Addressing\Contracts\StateDatasetSeeder;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;

beforeEach(function (): void {
    $this->seedCountry('US');
    $this->action = app(CityDatasetSeeder::class);
});

it('links same-name cities to their exact states without collapsing them', function (): void {
    app(StateDatasetSeeder::class)->execute([
        ['name' => 'Alpha', 'state_code' => 'AA', 'country_code' => 'US'],
        ['name' => 'Beta', 'state_code' => 'BB', 'country_code' => 'US'],
    ]);

    $this->action->execute([
        ['name' => 'Springfield', 'country_code' => 'US', 'state_code' => 'AA'],
        ['name' => 'Springfield', 'country_code' => 'US', 'state_code' => 'BB'],
    ]);

    $cities = City::where('name', 'Springfield')->get();
    $stateIds = State::query()->whereIn('code', ['AA', 'BB'])->pluck('id')->sort()->values()->all();

    expect($cities)->toHaveCount(2)
        ->and($cities->pluck('state_id')->sort()->values()->all())->toBe($stateIds);
});

it('stores city with null state when state_code is absent', function (): void {
    $this->action->execute([
        ['name' => 'No State City', 'country_code' => 'US'],
    ]);

    $city = City::where('name', 'No State City')->firstOrFail();

    expect($city->state_id)->toBeNull();
});

it('is idempotent', function (): void {
    app(StateDatasetSeeder::class)->execute([
        ['name' => 'Alpha', 'state_code' => 'AA', 'country_code' => 'US'],
    ]);

    $rows = [
        ['name' => 'City X', 'country_code' => 'US', 'state_code' => 'AA'],
    ];

    $first = $this->action->execute($rows);

    expect($first['created'])->toBe(1);

    $second = $this->action->execute($rows);

    expect($second['created'])->toBe(0)
        ->and($second['updated'])->toBe(0)
        ->and($second['skipped'])->toBe($first['created']);
});

it('updates existing city in place on re-seed', function (): void {
    app(StateDatasetSeeder::class)->execute([
        ['name' => 'Alpha', 'state_code' => 'AA', 'country_code' => 'US'],
    ]);

    $this->action->execute([
        ['name' => 'City X', 'country_code' => 'US', 'state_code' => 'AA', 'latitude' => 1.0],
    ]);

    $this->action->execute([
        ['name' => 'City X', 'country_code' => 'US', 'state_code' => 'AA', 'latitude' => 2.0],
    ]);

    expect(City::where('name', 'City X')->count())->toBe(1);
    expect(City::where('name', 'City X')->firstOrFail()->latitude)->toBe(2.0);
});
