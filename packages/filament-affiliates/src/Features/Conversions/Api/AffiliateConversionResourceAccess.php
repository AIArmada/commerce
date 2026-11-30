<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\Api;

use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;

final class AffiliateConversionResourceAccess
{
    public static function canViewAny(): bool
    {
        return AffiliateConversionResource::canViewAny();
    }
}
