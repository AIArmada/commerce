<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Programs;

use AIArmada\Rewards\Features\Programs\Api\RewardProgramDirectoryApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Queries\RewardProgramDirectoryQuery;
use AIArmada\Rewards\Features\Programs\Queries\RewardProgramLockQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardProgramLockApi::class, RewardProgramLockQuery::class);
        $app->bind(RewardProgramDirectoryApi::class, RewardProgramDirectoryQuery::class);
    }
}
