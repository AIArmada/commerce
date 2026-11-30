<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Models\TaxZone;

it('creates tax jurisdictions using canonical addressing state and area references', function (): void {
    $zone = TaxZone::create([
        'name' => 'California',
        'code' => 'US-CA',
        'country_id' => TaxGeography::country('US')->id,
        'state_id' => TaxGeography::state('US', 'CA')->id,
        'jurisdiction_level' => 'state',
    ]);

    expect($zone->state->code)->toBe('CA')
        ->and($zone->country->iso2)->toBe('US');

    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $district = app(SaveTaxZoneAction::class)->execute(['name' => 'Langkawi', 'code' => 'MY-LGK', 'country_id' => TaxGeography::country('MY')->id, 'jurisdiction_level' => 'district', 'area_ids' => [$area->id]]);

    expect($district->areas->modelKeys())->toBe([$area->id]);
});
