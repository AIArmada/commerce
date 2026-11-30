<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\Queries;

use AIArmada\FilamentAffiliates\Features\Identity\Api\AffiliateResourceAccess;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource;

final class AffiliateResourceAuthorization implements AffiliateResourceAccess
{
    public function canViewAny(): bool
    {
        return AffiliateResource::canViewAny();
    }
}
