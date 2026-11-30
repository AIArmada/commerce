<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Exceptions\TaxZoneNotFoundException;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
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

it('changes the jurisdiction country atomically when old areas are explicitly cleared', function (): void {
    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $action = app(SaveTaxZoneAction::class);
    $zone = $action->execute(['name' => 'Change country', 'code' => 'AUDIT-CHANGE', 'country_id' => TaxGeography::country('MY')->id, 'area_ids' => [$area->id]]);

    expect(fn () => $action->execute(['country_id' => TaxGeography::country('US')->id, 'area_ids' => [$area->id]], $zone->id))->toThrow(ValidationException::class)
        ->and($zone->refresh()->areas()->count())->toBe(1);

    $changed = $action->execute(['country_id' => TaxGeography::country('US')->id, 'state_id' => null, 'area_ids' => []], $zone->id);

    expect($changed->country_id)->toBe(TaxGeography::country('US')->id)
        ->and($changed->areas()->count())->toBe(0);
});

it('invalidates cached zone matches after coverage areas are changed', function (): void {
    $area = AddressArea::query()->where('source_id', 'my:district:kedah:langkawi')->firstOrFail();
    $action = app(SaveTaxZoneAction::class);
    $zone = $action->execute(['name' => 'Cached coverage', 'code' => 'AUDIT-CACHE', 'country_id' => TaxGeography::country('MY')->id, 'area_ids' => [$area->id]]);
    $resolver = app(TaxZoneResolverInterface::class);
    $context = ['address' => ['country' => 'MY']];

    expect(fn () => $resolver->resolve(null, $context))->toThrow(TaxZoneNotFoundException::class);
    $action->execute(['area_ids' => []], $zone->id);

    expect($resolver->resolve(null, $context)?->id)->toBe($zone->id);
});
