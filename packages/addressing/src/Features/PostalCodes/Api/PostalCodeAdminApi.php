<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Api;

interface PostalCodeAdminApi
{
    /** @return class-string */
    public function postalCodeModelClass(): string;

    /** @return class-string */
    public function areaPostalCodeModelClass(): string;

    /** @return list<array{area_id: string, relationship_type: ?string, is_primary: bool}> */
    public function manualCoverage(string $postalCodeId): array;
}
