<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Forms;

use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormFromTemplateAction;
use AIArmada\Feedback\Features\Forms\Api\CreatesFormsFromTemplates;
use AIArmada\Feedback\Features\Forms\Api\ReadsFormMetrics;
use AIArmada\Feedback\Features\Forms\Api\ReadsOwnedFormIdentity;
use AIArmada\Feedback\Features\Forms\Api\ReadsSubjectForms;
use AIArmada\Feedback\Features\Forms\Api\ReadsSubmissionForm;
use AIArmada\Feedback\Features\Forms\Models\FeedbackForm;
use AIArmada\Feedback\Features\Forms\Models\FeedbackTemplate;
use AIArmada\Feedback\Features\Forms\Policies\FeedbackFormPolicy;
use AIArmada\Feedback\Features\Forms\Policies\FeedbackTemplatePolicy;
use AIArmada\Feedback\Features\Forms\Queries\ReadFormMetricsQuery;
use AIArmada\Feedback\Features\Forms\Queries\ReadOwnedFormIdentityQuery;
use AIArmada\Feedback\Features\Forms\Queries\ReadSubjectFormsQuery;
use AIArmada\Feedback\Features\Forms\Queries\ReadSubmissionFormQuery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsSubjectForms::class, ReadSubjectFormsQuery::class);
        $app->bind(ReadsFormMetrics::class, ReadFormMetricsQuery::class);
        $app->bind(ReadsOwnedFormIdentity::class, ReadOwnedFormIdentityQuery::class);
        $app->bind(ReadsSubmissionForm::class, ReadSubmissionFormQuery::class);
        $app->bind(CreatesFormsFromTemplates::class, CreateFeedbackFormFromTemplateAction::class);
        Gate::policy(FeedbackForm::class, FeedbackFormPolicy::class);
        Gate::policy(FeedbackTemplate::class, FeedbackTemplatePolicy::class);
    }
}
