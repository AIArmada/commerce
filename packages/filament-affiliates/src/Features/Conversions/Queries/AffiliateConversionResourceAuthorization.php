<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\Queries;

use AIArmada\FilamentAffiliates\Features\Conversions\Api\AffiliateConversionResourceAccess;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;

final class AffiliateConversionResourceAuthorization implements AffiliateConversionResourceAccess
{
    public function canViewAny(): bool
    {
        return AffiliateConversionResource::canViewAny();
    }
}
