<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements;

use AIArmada\Rewards\Features\Entitlements\Actions\ManagePointsEntitlements;
use AIArmada\Rewards\Features\Entitlements\Actions\RecordConsumedPointsDispute;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardLockApi;
use AIArmada\Rewards\Features\Entitlements\Api\RewardDecisionHistoryApi;
use AIArmada\Rewards\Features\Entitlements\Api\RewardDisputeApi;
use AIArmada\Rewards\Features\Entitlements\Api\RewardPointsEntitlementApi;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardAwardLockQuery;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardDecisionHistoryQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardAwardLockApi::class, RewardAwardLockQuery::class);
        $app->bind(RewardDecisionHistoryApi::class, RewardDecisionHistoryQuery::class);
        $app->bind(RewardDisputeApi::class, RecordConsumedPointsDispute::class);
        $app->bind(RewardPointsEntitlementApi::class, ManagePointsEntitlements::class);
    }
}
