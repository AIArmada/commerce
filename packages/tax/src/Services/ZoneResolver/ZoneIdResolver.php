<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\ZoneResolver;

use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Support\Str;

final class ZoneIdResolver implements TaxZoneResolverInterface
{
    public function resolve(?string $zoneId, array $context): ?TaxZone
    {
        if ($zoneId === null || ! Str::isUuid($zoneId)) {
            return null;
        }

        return TaxOwnerScope::apply(TaxZone::query(), $context)
            ->whereKey($zoneId)
            ->active()
            ->first();
    }
}
