<?php

declare(strict_types=1);

namespace AIArmada\Contacting;

use AIArmada\Contacting\Contracts\PublicHtmlFetcher;
use AIArmada\Contacting\Drivers\PinnedPublicHtmlFetcher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class ContactingServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('contacting')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function register(): void
    {
        parent::register();

        $this->app->bind(PublicHtmlFetcher::class, PinnedPublicHtmlFetcher::class);

        $this->app->register(Features\ContactMethods\FeatureServiceProvider::class);
        $this->app->register(Features\SocialProfiles\FeatureServiceProvider::class);
    }
}
