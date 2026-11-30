<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Api;

use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\FollowResource;

final class FollowResourceAccess
{
    public static function canViewAny(): bool
    {
        return FollowResource::canViewAny();
    }
}
