<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentEngagement\Features\Subscriptions\Extensions\AdminPanelContribution::class, \AIArmada\FilamentEngagement\Contracts\AdminPanelContribution::class);

        $app->bind(Api\SubscriptionResourceAccess::class, Queries\SubscriptionResourceAuthorization::class);
    }
}
