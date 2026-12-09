<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps\Api;

use AIArmada\Addressing\Features\ResolutionGaps\Models\ResolutionGap;
use Illuminate\Database\Eloquent\Model;

interface ResolutionGapAdminApi
{
    public const RESOLUTION_GAP_MODEL = ResolutionGap::class;

    /** @return array<string, string> */
    public function roleOptions(?Model $owner): array;
}
