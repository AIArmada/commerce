<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance;

use AIArmada\Rewards\Features\Finance\Actions\ManageRewardBudget;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetReadApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayeeSelectionApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Finance\Queries\RewardBudgetReadQuery;
use AIArmada\Rewards\Features\Finance\Queries\RewardPayeeSelectionQuery;
use AIArmada\Rewards\Features\Finance\Queries\RewardPayoutQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardBudgetApi::class, ManageRewardBudget::class);
        $app->bind(RewardBudgetReadApi::class, RewardBudgetReadQuery::class);
        $app->bind(RewardPayoutQueryApi::class, RewardPayoutQuery::class);
        $app->bind(RewardPayeeSelectionApi::class, RewardPayeeSelectionQuery::class);
    }
}
