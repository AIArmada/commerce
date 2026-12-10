<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentEngagement\Features\Interactions\Extensions\AdminPanelContribution::class, \AIArmada\FilamentEngagement\Contracts\AdminPanelContribution::class);

        $app->bind(Api\BookmarkResourceAccess::class, Queries\BookmarkResourceAuthorization::class);
        $app->bind(Api\FollowResourceAccess::class, Queries\FollowResourceAuthorization::class);
        $app->bind(Api\ResponseResourceAccess::class, Queries\ResponseResourceAuthorization::class);
    }
}
