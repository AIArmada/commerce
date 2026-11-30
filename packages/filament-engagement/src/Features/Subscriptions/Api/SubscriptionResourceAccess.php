<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions\Api;

use AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Resources\SubscriptionResource;

final class SubscriptionResourceAccess
{
    public static function canViewAny(): bool
    {
        return SubscriptionResource::canViewAny();
    }
}
