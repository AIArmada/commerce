<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Queries;

use AIArmada\FilamentEngagement\Features\Interactions\Api\ResponseResourceAccess;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\ResponseResource;

final class ResponseResourceAuthorization implements ResponseResourceAccess
{
    public function canViewAny(): bool
    {
        return ResponseResource::canViewAny();
    }
}
