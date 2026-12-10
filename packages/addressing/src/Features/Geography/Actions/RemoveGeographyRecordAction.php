<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use Illuminate\Support\Facades\DB;

final readonly class RemoveGeographyRecordAction
{
    public function state(string $stateId): void
    {
        DB::table('states')->where('id', $stateId)->delete();
    }

    public function country(string $countryId): void
    {
        DB::table('countries')->where('id', $countryId)->delete();
    }

    public function area(string $areaId): void
    {
        DB::table('address_areas')->where('id', $areaId)->delete();
    }
}
