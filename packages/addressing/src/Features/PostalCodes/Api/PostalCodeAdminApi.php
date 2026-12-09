<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Api;

use AIArmada\Addressing\Features\PostalCodes\Models\AddressAreaPostalCode;
use AIArmada\Addressing\Features\PostalCodes\Models\PostalCode;

interface PostalCodeAdminApi
{
    public const POSTAL_CODE_MODEL = PostalCode::class;

    public const AREA_POSTAL_CODE_MODEL = AddressAreaPostalCode::class;

    /** @return list<array{area_id: string, relationship_type: ?string, is_primary: bool}> */
    public function manualCoverage(string $postalCodeId): array;
}
