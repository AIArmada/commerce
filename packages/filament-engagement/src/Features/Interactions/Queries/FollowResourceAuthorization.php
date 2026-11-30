<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Queries;

use AIArmada\FilamentEngagement\Features\Interactions\Api\FollowResourceAccess;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Resources\FollowResource;

final class FollowResourceAuthorization implements FollowResourceAccess
{
    public function canViewAny(): bool
    {
        return FollowResource::canViewAny();
    }
}
