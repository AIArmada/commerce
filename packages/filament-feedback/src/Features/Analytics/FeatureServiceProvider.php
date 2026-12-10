<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Analytics;

use AIArmada\FilamentFeedback\Contracts\AdminPanelContribution;
use AIArmada\FilamentFeedback\Features\Analytics\Queries\FeedbackDashboardMemo;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->scoped(FeedbackDashboardMemo::class);
    }
}
