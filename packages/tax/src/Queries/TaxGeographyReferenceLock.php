<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TaxGeographyReferenceLock
{
    public static function lockCountryAndState(?string $countryId, ?string $stateId, ?string $connection): void
    {
        $geography = app(GeographyAdminApi::class);
        $countryClass = ModelClassGuard::assertModelClass($geography->countryModelClass());
        $stateClass = ModelClassGuard::assertModelClass($geography->stateModelClass());

        if ($countryId !== null && (! Str::isUuid($countryId)
            || $countryClass::on($connection)->whereKey($countryId)->sharedLock()->first(['id']) === null)) {
            throw ValidationException::withMessages(['country_id' => 'Select an existing addressing country.']);
        }

        if ($stateId !== null && ($countryId === null || ! Str::isUuid($stateId)
            || $stateClass::on($connection)->whereKey($stateId)->where('country_id', $countryId)->sharedLock()->first(['id']) === null)) {
            throw ValidationException::withMessages(['state_id' => 'The state must belong to the selected addressing country.']);
        }
    }

    /** @param list<string> $areaIds */
    public static function lockAreas(array $areaIds, ?string $countryId, ?string $connection): void
    {
        if ($areaIds === []) {
            return;
        }

        foreach ($areaIds as $areaId) {
            if (! Str::isUuid($areaId)) {
                throw ValidationException::withMessages(['area_ids' => 'Select valid addressing areas.']);
            }
        }

        $areaClass = ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass());

        $lockedIds = $countryId === null
            ? []
            : $areaClass::on($connection)
                ->whereKey($areaIds)
                ->where('country_id', $countryId)
                ->where('is_active', true)
                ->orderBy('id')
                ->sharedLock()
                ->pluck('id')
                ->all();

        if (count($lockedIds) !== count($areaIds)) {
            throw ValidationException::withMessages(['area_ids' => 'Every coverage area must be active and belong to the selected country.']);
        }
    }
}
