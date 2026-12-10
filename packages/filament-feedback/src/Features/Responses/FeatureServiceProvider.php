<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentFeedback\Features\Responses\Extensions\AdminPanelContribution::class, \AIArmada\FilamentFeedback\Contracts\AdminPanelContribution::class);

        $app->bind(Api\FeedbackResponseResourceAccess::class, Queries\FeedbackResponseResourceAuthorization::class);
    }
}
