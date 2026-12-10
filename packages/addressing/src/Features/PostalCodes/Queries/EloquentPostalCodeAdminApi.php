<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Queries;

use AIArmada\Addressing\Features\PostalCodes\Api\PostalCodeAdminApi;
use AIArmada\Addressing\Features\PostalCodes\Models\AddressAreaPostalCode;
use AIArmada\Addressing\Features\PostalCodes\Models\PostalCode;

final readonly class EloquentPostalCodeAdminApi implements PostalCodeAdminApi
{
    public function postalCodeModelClass(): string
    {
        return PostalCode::class;
    }

    public function areaPostalCodeModelClass(): string
    {
        return AddressAreaPostalCode::class;
    }

    public function manualCoverage(string $postalCodeId): array
    {
        return array_values(AddressAreaPostalCode::query()
            ->where('postal_code_id', $postalCodeId)
            ->where('source', 'manual')
            ->whereNull('source_id')
            ->get(['address_area_id', 'relationship_type', 'is_primary'])
            ->map(static fn (AddressAreaPostalCode $link): array => [
                'area_id' => (string) $link->address_area_id,
                'relationship_type' => is_string($link->relationship_type) ? $link->relationship_type : null,
                'is_primary' => (bool) $link->is_primary,
            ])
            ->all());
    }
}
