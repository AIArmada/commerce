<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions;

use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->bind(Api\BookmarkResourceAccess::class, Queries\BookmarkResourceAuthorization::class);
        $app->bind(Api\FollowResourceAccess::class, Queries\FollowResourceAuthorization::class);
        $app->bind(Api\ResponseResourceAccess::class, Queries\ResponseResourceAuthorization::class);
    }
}
