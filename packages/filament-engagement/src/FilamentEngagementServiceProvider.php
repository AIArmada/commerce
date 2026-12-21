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
