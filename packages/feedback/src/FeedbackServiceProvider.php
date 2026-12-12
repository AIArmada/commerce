<?php

declare(strict_types=1);

namespace AIArmada\Feedback;

use AIArmada\Feedback\Contracts\AnswerNormalizer;
use AIArmada\Feedback\Contracts\InvitationUrlGenerator;
use AIArmada\Feedback\Drivers\AnswerValueNormalizer;
use AIArmada\Feedback\Drivers\InvitationUrlGenerator as DefaultInvitationUrlGenerator;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class FeedbackServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('feedback')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function registeringPackage(): void
    {
        $this->app->bind(InvitationUrlGenerator::class, DefaultInvitationUrlGenerator::class);
        $this->app->bind(AnswerNormalizer::class, AnswerValueNormalizer::class);

        $this->app->register(Features\Analytics\FeatureServiceProvider::class);
        $this->app->register(Features\Forms\FeatureServiceProvider::class);
        $this->app->register(Features\Invitations\FeatureServiceProvider::class);
        $this->app->register(Features\Responses\FeatureServiceProvider::class);
        $this->app->register(Features\Testimonials\FeatureServiceProvider::class);
    }
}
