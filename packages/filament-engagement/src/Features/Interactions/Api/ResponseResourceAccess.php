<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Api;

use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\ResponseResource;

final class ResponseResourceAccess
{
    public static function canViewAny(): bool
    {
        return ResponseResource::canViewAny();
    }
}
