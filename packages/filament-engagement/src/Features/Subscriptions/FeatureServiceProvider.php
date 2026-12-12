<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions;

use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->bind(Api\SubscriptionResourceAccess::class, Queries\SubscriptionResourceAuthorization::class);
    }
}
