<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\Api;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource;

final class TrackedPropertyResourceAccess
{
    public static function canViewAny(): bool
    {
        return TrackedPropertyResource::canViewAny();
    }
}
