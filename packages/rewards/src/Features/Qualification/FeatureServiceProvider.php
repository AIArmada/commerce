<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Qualification;

use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardPreviewEvaluator::class, RewardPreviewEngine::class);
    }
}
