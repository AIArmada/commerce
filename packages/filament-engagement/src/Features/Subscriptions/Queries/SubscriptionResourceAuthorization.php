<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions\Queries;

use AIArmada\FilamentEngagement\Features\Subscriptions\Api\SubscriptionResourceAccess;
use AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Resources\SubscriptionResource;

final class SubscriptionResourceAuthorization implements SubscriptionResourceAccess
{
    public function canViewAny(): bool
    {
        return SubscriptionResource::canViewAny();
    }
}
