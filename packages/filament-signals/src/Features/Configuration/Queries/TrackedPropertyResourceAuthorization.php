<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\Queries;

use AIArmada\FilamentSignals\Features\Configuration\Api\TrackedPropertyResourceAccess;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource;

final class TrackedPropertyResourceAuthorization implements TrackedPropertyResourceAccess
{
    public function canViewAny(): bool
    {
        return TrackedPropertyResource::canViewAny();
    }
}
