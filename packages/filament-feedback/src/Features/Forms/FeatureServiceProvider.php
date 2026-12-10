<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentFeedback\Features\Forms\Extensions\AdminPanelContribution::class, \AIArmada\FilamentFeedback\Contracts\AdminPanelContribution::class);

        $app->bind(Api\FeedbackFormResourceAccess::class, Queries\FeedbackFormResourceAuthorization::class);
    }
}
