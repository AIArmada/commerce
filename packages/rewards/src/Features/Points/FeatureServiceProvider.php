<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points;

use AIArmada\Rewards\Features\Points\Actions\ManageRewardPoints;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardPointsApi::class, ManageRewardPoints::class);
    }
}
