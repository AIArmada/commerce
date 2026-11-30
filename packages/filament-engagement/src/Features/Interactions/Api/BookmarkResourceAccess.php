<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Api;

use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\BookmarkResource;

final class BookmarkResourceAccess
{
    public static function canViewAny(): bool
    {
        return BookmarkResource::canViewAny();
    }
}
