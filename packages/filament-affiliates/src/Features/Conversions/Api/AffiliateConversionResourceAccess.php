<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\Api;

interface AffiliateConversionResourceAccess
{
    public function canViewAny(): bool;
}
