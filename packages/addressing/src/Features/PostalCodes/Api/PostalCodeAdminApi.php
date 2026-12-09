<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Api;

interface PostalCodeAdminApi
{
    public function postalCodeModelClass(): string;

    public function areaPostalCodeModelClass(): string;

    /** @return list<array{area_id: string, relationship_type: ?string, is_primary: bool}> */
    public function manualCoverage(string $postalCodeId): array;
}
