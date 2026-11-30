<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions\Api;

interface SubscriptionResourceAccess
{
    public function canViewAny(): bool;
}
