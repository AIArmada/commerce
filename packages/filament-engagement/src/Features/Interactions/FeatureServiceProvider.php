<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions;

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\BookmarkCollectionPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\BookmarkPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\FollowPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\ReactionPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\ResponsePolicy;
use Illuminate\Support\Facades\Gate;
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

    public function boot(): void
    {
        Gate::policy(Bookmark::class, BookmarkPolicy::class);
        Gate::policy(BookmarkCollection::class, BookmarkCollectionPolicy::class);
        Gate::policy(Follow::class, FollowPolicy::class);
        Gate::policy(Reaction::class, ReactionPolicy::class);
        Gate::policy(Response::class, ResponsePolicy::class);
    }
}
