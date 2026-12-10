<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Features\Geography\Api\ResolutionAliasMaintenance;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaName;

final readonly class PruneDuplicateManualAliasesAction implements ResolutionAliasMaintenance
{
    public function pruneDuplicates(string $countryCode): int
    {
        return (new AddressAreaName)->getConnection()->transaction(static function () use ($countryCode): int {
            return AddressAreaName::query()
                ->where('source', 'manual')
                ->whereHas('area', static fn ($query) => $query->where('country_code', $countryCode))
                ->whereExists(static function ($query): void {
                    $query->selectRaw('1')
                        ->from('address_area_names as provider_alias')
                        ->whereColumn('provider_alias.address_area_id', 'address_area_names.address_area_id')
                        ->whereColumn('provider_alias.name', 'address_area_names.name')
                        ->where('provider_alias.source', '!=', 'manual');
                })
                ->delete();
        });
    }
}
