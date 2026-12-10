<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Contracts\GeographyRemovalGuard;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressReferenceMaintenance;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressReferenceReader;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaName;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRole;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use AIArmada\Addressing\Features\PostalCodes\Api\AreaCoverageMaintenance;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class ClearGeographyReferencesAction implements GeographyReferenceMaintenance
{
    /** @param iterable<GeographyRemovalGuard> $guards */
    public function __construct(
        private AddressReferenceMaintenance $addresses,
        private AddressReferenceReader $references,
        private AreaCoverageMaintenance $coverage,
        private iterable $guards,
    ) {}

    public function clearState(string $stateId): void
    {
        (new State)->getConnection()->transaction(function () use ($stateId): void {
            $state = State::query()->whereKey($stateId)->lockForUpdate()->firstOrFail();
            $this->assertCanRemove('state', $stateId, spl_object_id($state->getConnection()));

            City::query()->where('state_id', $stateId)->update(['state_id' => null]);
            AddressAreaStateLink::query()->where('state_id', $stateId)->delete();
            AddressAreaStateBridge::forgetState($stateId);

            $this->addresses->clearState($stateId);
        });
    }

    public function clearCity(string $cityId): void
    {
        $this->addresses->clearCity($cityId);
    }

    public function clearArea(string $areaId): void
    {
        (new AddressArea)->getConnection()->transaction(function () use ($areaId): void {
            $area = AddressArea::query()->whereKey($areaId)->lockForUpdate()->firstOrFail();
            $this->assertCanRemove('area', $areaId, spl_object_id($area->getConnection()));

            $this->addresses->clearArea($areaId);
            $this->coverage->clearArea($areaId);
            AddressAreaName::query()->where('address_area_id', $areaId)->delete();
            AddressAreaRole::query()->where('address_area_id', $areaId)->delete();
            AddressAreaStateLink::query()->where('address_area_id', $areaId)->delete();
            AddressAreaRelationship::query()
                ->where('parent_address_area_id', $areaId)
                ->orWhere('child_address_area_id', $areaId)
                ->delete();
            AddressArea::query()->where('parent_id', $areaId)->update(['parent_id' => null]);
            AddressAreaStateBridge::forgetAll();
        });
    }

    public function clearCountry(string $countryId): void
    {
        (new AddressCountry)->getConnection()->transaction(function () use ($countryId): void {
            $country = AddressCountry::query()->whereKey($countryId)->lockForUpdate()->firstOrFail();
            $this->assertCanRemove('country', $countryId, spl_object_id($country->getConnection()));

            $referenced = State::query()->where('country_id', $countryId)->exists()
                || City::query()->where('country_id', $countryId)->exists()
                || AddressArea::query()->where('country_id', $countryId)->exists()
                || $this->references->hasCountryReferences($countryId);

            if ($referenced) {
                throw new DomainException('Countries with states, cities, areas, or addresses cannot be deleted.');
            }

            DB::table('country_currency_links')->where('country_id', $countryId)->delete();
            DB::table('country_timezone_links')->where('country_id', $countryId)->delete();
        });
    }

    private function assertCanRemove(string $kind, string $id, int $connectionInstanceId): void
    {
        foreach ($this->guards as $guard) {
            $guard->assertCanRemove($kind, $id, $connectionInstanceId);
        }
    }
}
