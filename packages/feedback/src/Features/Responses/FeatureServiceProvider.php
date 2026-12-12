<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses;

use AIArmada\Feedback\Features\Responses\Actions\DeleteResponseDependenciesAction;
use AIArmada\Feedback\Features\Responses\Api\DeletesResponseDependencies;
use AIArmada\Feedback\Features\Responses\Api\ReadsResponseMetrics;
use AIArmada\Feedback\Features\Responses\Api\ReadsSubjectFeedbackMetrics;
use AIArmada\Feedback\Features\Responses\Api\ReadsSubjectResponses;
use AIArmada\Feedback\Features\Responses\Api\ReadsTestimonialSource;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Feedback\Features\Responses\Policies\FeedbackResponsePolicy;
use AIArmada\Feedback\Features\Responses\Queries\ReadResponseMetricsQuery;
use AIArmada\Feedback\Features\Responses\Queries\ReadSubjectFeedbackMetricsQuery;
use AIArmada\Feedback\Features\Responses\Queries\ReadSubjectResponsesQuery;
use AIArmada\Feedback\Features\Responses\Queries\ReadTestimonialSourceQuery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsSubjectResponses::class, ReadSubjectResponsesQuery::class);
        $app->bind(ReadsResponseMetrics::class, ReadResponseMetricsQuery::class);
        $app->bind(ReadsSubjectFeedbackMetrics::class, ReadSubjectFeedbackMetricsQuery::class);
        $app->bind(ReadsTestimonialSource::class, ReadTestimonialSourceQuery::class);
        $app->bind(DeletesResponseDependencies::class, DeleteResponseDependenciesAction::class);
        Gate::policy(FeedbackResponse::class, FeedbackResponsePolicy::class);
    }
}
