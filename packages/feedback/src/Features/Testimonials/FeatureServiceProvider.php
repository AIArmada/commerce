<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Testimonials;

use AIArmada\Feedback\Features\Testimonials\Actions\ExtractFeedbackTestimonialAction;
use AIArmada\Feedback\Features\Testimonials\Actions\ManageTestimonialDependenciesAction;
use AIArmada\Feedback\Features\Testimonials\Api\ExtractsTestimonials;
use AIArmada\Feedback\Features\Testimonials\Api\ManagesTestimonialDependencies;
use AIArmada\Feedback\Features\Testimonials\Api\ReadsSubjectTestimonials;
use AIArmada\Feedback\Features\Testimonials\Api\ReadsTestimonialMetrics;
use AIArmada\Feedback\Features\Testimonials\Models\FeedbackTestimonial;
use AIArmada\Feedback\Features\Testimonials\Policies\FeedbackTestimonialPolicy;
use AIArmada\Feedback\Features\Testimonials\Queries\ReadSubjectTestimonialsQuery;
use AIArmada\Feedback\Features\Testimonials\Queries\ReadTestimonialMetricsQuery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsSubjectTestimonials::class, ReadSubjectTestimonialsQuery::class);
        $app->bind(ReadsTestimonialMetrics::class, ReadTestimonialMetricsQuery::class);
        $app->bind(ExtractsTestimonials::class, ExtractFeedbackTestimonialAction::class);
        $app->bind(ManagesTestimonialDependencies::class, ManageTestimonialDependenciesAction::class);
        Gate::policy(FeedbackTestimonial::class, FeedbackTestimonialPolicy::class);
    }
}
