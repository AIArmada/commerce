<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Validation\ValidationException;

it('matches any of the linked canonical areas without treating an empty address as local', function (): void {
    $country = TaxGeography::country('MY');
    $areas = AddressArea::query()->whereIn('source_id', ['my:district:kedah:langkawi', 'my:state:wilayah-persekutuan-labuan'])->pluck('id')->all();
    $zone = app(SaveTaxZoneAction::class)->execute(['name' => 'Designated areas', 'code' => 'AREAS', 'country_id' => $country->id, 'area_ids' => $areas]);

    foreach ($areas as $area) {
        expect(TaxZone::forGeography(new ResolvedAddressGeographyData($country->id, 'MY', null, [$area]))->first()?->id)->toBe($zone->id);
    }

    expect(TaxZone::forGeography(new ResolvedAddressGeographyData($country->id, 'MY', null, []))->exists())->toBeFalse();
});

it('rejects a coverage association outside the jurisdiction country', function (): void {
    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();

    expect(fn () => app(SaveTaxZoneAction::class)->execute(['name' => 'Invalid', 'code' => 'INVALID', 'country_id' => TaxGeography::country('US')->id, 'area_ids' => [$area->id]]))->toThrow(ValidationException::class)
        ->and(TaxZone::query()->where('code', 'INVALID')->exists())->toBeFalse();
});
