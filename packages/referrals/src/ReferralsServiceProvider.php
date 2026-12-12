<?php

declare(strict_types=1);

namespace AIArmada\Referrals;

use AIArmada\Affiliates\Contracts\AffiliateAwardPolicy;
use AIArmada\Affiliates\Data\AwardRecipient;
use AIArmada\Affiliates\Features\Conversions\Api\AwardPosting;
use AIArmada\Referrals\Contracts\ReferralAffiliateResolver;
use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Drivers\AffiliatesCashFulfillment;
use AIArmada\Referrals\Drivers\ManualReferralFulfillment;
use AIArmada\Referrals\Drivers\ReferralRewardFulfillmentRouter;
use AIArmada\Referrals\Drivers\RewardsPointsFulfillment;
use AIArmada\Referrals\Drivers\VouchersReferralFulfillment;
use AIArmada\Referrals\EntryPoints\Commands\ExpireReferralInvitesCommand;
use AIArmada\Referrals\Support\NullReferralAffiliateResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Features\Entitlements\Api\RewardPointsEntitlementApi;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCreator;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherExpiry;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class ReferralsServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('referrals')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                ExpireReferralInvitesCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $drivers = [];
        $configuredDrivers = config('referrals.fulfillment.drivers', []);

        if (is_array($configuredDrivers['manual'] ?? null) && ($configuredDrivers['manual']['enabled'] ?? false)) {
            $this->app->singleton(ManualReferralFulfillment::class);
            $drivers['manual'] = ManualReferralFulfillment::class;
        }

        if (is_array($configuredDrivers['voucher'] ?? null)
            && ($configuredDrivers['voucher']['enabled'] ?? false)
            && \interface_exists(VoucherCreator::class)
            && \interface_exists(VoucherExpiry::class)
            && \class_exists(Voucher::class)) {
            $this->app->singleton(VouchersReferralFulfillment::class);
            $drivers['voucher'] = VouchersReferralFulfillment::class;
        }

        if (is_array($configuredDrivers['affiliate_cash'] ?? null)
            && ($configuredDrivers['affiliate_cash']['enabled'] ?? false)
            && \class_exists(AwardRecipient::class)
            && \interface_exists(AwardPosting::class)
            && \interface_exists(AffiliateAwardPolicy::class)) {
            $this->app->singleton(AffiliatesCashFulfillment::class);
            $drivers['affiliate_cash'] = AffiliatesCashFulfillment::class;
        }

        if (is_array($configuredDrivers['reward_points'] ?? null)
            && ($configuredDrivers['reward_points']['enabled'] ?? false)
            && \interface_exists(RewardPointsEntitlementApi::class)
            && \interface_exists(RewardSourceFactReader::class)
            && \class_exists(RewardSourceFact::class)) {
            $this->app->singleton(RewardsPointsFulfillment::class);
            $drivers['reward_points'] = RewardsPointsFulfillment::class;
        }

        $this->app->singleton(ReferralRewardFulfillment::class, function ($app) use ($drivers): ReferralRewardFulfillment {
            return new ReferralRewardFulfillmentRouter($app, $drivers);
        });
        $this->app->bind(ReferralAffiliateResolver::class, NullReferralAffiliateResolver::class);
    }
}
