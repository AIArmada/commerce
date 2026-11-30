<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions;

use AIArmada\FilamentEngagement\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\SubscriptionResourceAccess::class, Queries\SubscriptionResourceAuthorization::class);
    }

    public function boot(Application $app): void {}
}
