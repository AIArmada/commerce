<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Queries;

use AIArmada\FilamentEngagement\Features\Interactions\Api\BookmarkResourceAccess;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkResource;

final class BookmarkResourceAuthorization implements BookmarkResourceAccess
{
    public function canViewAny(): bool
    {
        return BookmarkResource::canViewAny();
    }
}
