<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\Api;

use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource;

final class AffiliateResourceAccess
{
    public static function canViewAny(): bool
    {
        return AffiliateResource::canViewAny();
    }
}
