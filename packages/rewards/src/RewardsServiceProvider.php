<?php

declare(strict_types=1);

namespace AIArmada\Rewards;

use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use AIArmada\Rewards\Contracts\RewardReadinessChecker;
use AIArmada\Rewards\Contracts\RewardRecipientResolver;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Drivers\ManualRewardPayoutExecutor;
use AIArmada\Rewards\Drivers\ManualRewardPayoutMethodCatalog;
use AIArmada\Rewards\Drivers\MorphRewardRecipientResolver;
use AIArmada\Rewards\Drivers\NullRewardBenefitCouponFulfillment;
use AIArmada\Rewards\Drivers\NullRewardCorrectionKeySource;
use AIArmada\Rewards\Drivers\NullRewardFinancialReadinessChecker;
use AIArmada\Rewards\Drivers\NullRewardGratitudePlanner;
use AIArmada\Rewards\Drivers\NullRewardReadinessChecker;
use AIArmada\Rewards\Drivers\NullRewardReservationResolver;
use AIArmada\Rewards\Drivers\NullRewardSourceFactReader;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Commands\ApplyRewardSourceCorrectionsCommand;
use AIArmada\Rewards\Features\Points\EntryPoints\Commands\ExpireRewardPointLotsCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class RewardsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('rewards')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                ExpireRewardPointLotsCommand::class,
                ApplyRewardSourceCorrectionsCommand::class,
            ]);
    }

    public function registeringPackage(): void
    {
        $this->app->bind(RewardSourceFactReader::class, NullRewardSourceFactReader::class);
        $this->app->bind(RewardReservationResolver::class, NullRewardReservationResolver::class);
        $this->app->bind(RewardReadinessChecker::class, NullRewardReadinessChecker::class);
        $this->app->bind(RewardFinancialReadinessChecker::class, NullRewardFinancialReadinessChecker::class);
        $this->app->bind(RewardPayoutExecutor::class, ManualRewardPayoutExecutor::class);
        $this->app->bind(RewardPayoutMethodCatalog::class, ManualRewardPayoutMethodCatalog::class);
        $this->app->bind(RewardBenefitCouponFulfillment::class, NullRewardBenefitCouponFulfillment::class);
        $this->app->bind(RewardRecipientResolver::class, MorphRewardRecipientResolver::class);
        $this->app->bind(RewardCorrectionKeySource::class, NullRewardCorrectionKeySource::class);
        $this->app->bind(RewardGratitudePlanner::class, NullRewardGratitudePlanner::class);

        $this->app->register(Features\Benefits\FeatureServiceProvider::class);
        $this->app->register(Features\Enrollment\FeatureServiceProvider::class);
        $this->app->register(Features\Entitlements\FeatureServiceProvider::class);
        $this->app->register(Features\Finance\FeatureServiceProvider::class);
        $this->app->register(Features\Points\FeatureServiceProvider::class);
        $this->app->register(Features\Programs\FeatureServiceProvider::class);
        $this->app->register(Features\Qualification\FeatureServiceProvider::class);
    }
}
