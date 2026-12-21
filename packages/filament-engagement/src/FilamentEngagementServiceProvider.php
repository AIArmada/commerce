<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement;

use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\BookmarkCollectionPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\BookmarkPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\FollowPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\ReactionPolicy;
use AIArmada\FilamentEngagement\Features\Interactions\EntryPoints\Filament\Policies\ResponsePolicy;
use AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Policies\ReminderPolicy;
use AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Policies\SubscriptionPolicy;
use Illuminate\Support\Facades\Gate;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FilamentEngagementServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-engagement')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->register(Features\Interactions\FeatureServiceProvider::class);
        $this->app->register(Features\Overview\FeatureServiceProvider::class);
        $this->app->register(Features\Reminders\FeatureServiceProvider::class);
        $this->app->register(Features\Subscriptions\FeatureServiceProvider::class);

        $this->app->singleton(FilamentEngagementPlugin::class);
    }

    public function packageBooted(): void
    {
        Gate::policy(Bookmark::class, BookmarkPolicy::class);
        Gate::policy(BookmarkCollection::class, BookmarkCollectionPolicy::class);
        Gate::policy(Follow::class, FollowPolicy::class);
        Gate::policy(Reaction::class, ReactionPolicy::class);
        Gate::policy(Response::class, ResponsePolicy::class);
        Gate::policy(Reminder::class, ReminderPolicy::class);
        Gate::policy(Subscription::class, SubscriptionPolicy::class);

        if ($this->app->bound(PermissionCatalog::class)) {
            $catalog = app(PermissionCatalog::class);
            $catalog->registerModelActions(Bookmark::class, ['viewAny', 'view', 'update']);
            $catalog->registerModelActions(BookmarkCollection::class, ['viewAny', 'view', 'create', 'update']);
            $catalog->registerModelActions(Follow::class, ['viewAny', 'view', 'update']);
            $catalog->registerModelActions(Reaction::class, ['viewAny', 'view', 'update']);
            $catalog->registerModelActions(Response::class, ['viewAny', 'view', 'update']);
            $catalog->registerModelActions(Reminder::class, ['viewAny', 'view', 'update']);
            $catalog->registerModelActions(Subscription::class, ['viewAny', 'view', 'update']);
        }
    }
}
