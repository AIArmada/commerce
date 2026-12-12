<?php

declare(strict_types=1);

namespace AIArmada\Engagement;

use AIArmada\Engagement\Contracts\EngagementPolicyResolver;
use AIArmada\Engagement\Contracts\ShareUrlGenerator;
use AIArmada\Engagement\Features\Counters\EntryPoints\Commands\ReconcileEngagementCountersCommand;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Reminders\EntryPoints\Commands\SendDueRemindersCommand;
use AIArmada\Engagement\Features\Subscriptions\EntryPoints\Commands\MatchSubscriptionsCommand;
use AIArmada\Engagement\Integrations\Events\EngagementEventEngagementManager;
use AIArmada\Engagement\Services\DefaultEngagementPolicyResolver;
use AIArmada\Engagement\Services\DefaultShareUrlGenerator;
use AIArmada\Events\Contracts\EventEngagementManager;
use AIArmada\Events\EventsServiceProvider;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class EngagementServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('engagement')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                MatchSubscriptionsCommand::class,
                ReconcileEngagementCountersCommand::class,
                SendDueRemindersCommand::class,
            ]);
    }

    public function registeringPackage(): void
    {
        $this->app->singleton('engagement', fn ($app): ManageInteractionsAction => $app->make(ManageInteractionsAction::class));

        $this->app->bind(EngagementPolicyResolver::class, DefaultEngagementPolicyResolver::class);
        $this->app->bind(ShareUrlGenerator::class, DefaultShareUrlGenerator::class);

        $this->registerEventsIntegration();

        $this->app->register(Features\Counters\FeatureServiceProvider::class);
        $this->app->register(Features\Interactions\FeatureServiceProvider::class);
        $this->app->register(Features\Reminders\FeatureServiceProvider::class);
        $this->app->register(Features\Subscriptions\FeatureServiceProvider::class);
    }

    private function registerEventsIntegration(): void
    {
        if (! \class_exists(EventsServiceProvider::class)) {
            return;
        }

        if (! \interface_exists(EventEngagementManager::class)) {
            return;
        }

        $this->app->bind(
            EventEngagementManager::class,
            EngagementEventEngagementManager::class,
        );
    }
}
