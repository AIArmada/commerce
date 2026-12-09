<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps\Queries;

use AIArmada\Addressing\Features\ResolutionGaps\Api\ResolutionGapAdminApi;
use AIArmada\Addressing\Features\ResolutionGaps\Models\ResolutionGap;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentResolutionGapAdminApi implements ResolutionGapAdminApi
{
    public function roleOptions(?Model $owner): array
    {
        return ResolutionGap::query()
            ->forOwner($owner, true)
            ->distinct()
            ->orderBy('role')
            ->pluck('role', 'role')
            ->mapWithKeys(static fn (string $role): array => [$role => str_replace('_', ' ', ucfirst($role))])
            ->all();
    }
}
