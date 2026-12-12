<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses;

use AIArmada\FilamentFeedback\Contracts\AdminPanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->bind(Api\FeedbackResponseResourceAccess::class, Queries\FeedbackResponseResourceAuthorization::class);
    }
}
