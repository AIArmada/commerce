<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Actions;

use AIArmada\Addressing\Features\PostalCodes\Api\AreaCoverageMaintenance;
use Illuminate\Support\Facades\DB;

final readonly class ClearAreaCoverageAction implements AreaCoverageMaintenance
{
    public function clearArea(string $areaId): void
    {
        DB::table('address_area_postal_codes')->where('address_area_id', $areaId)->delete();
    }

    public function clearPostalCode(string $postalCodeId): void
    {
        DB::table('address_area_postal_codes')->where('postal_code_id', $postalCodeId)->delete();
    }
}
