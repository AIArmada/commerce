<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates;

use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;
use AIArmada\Communications\Features\Templates\Policies\CommunicationTemplatePolicy;
use AIArmada\Communications\Features\Templates\Queries\TemplateRelationModelsResolver;
use AIArmada\Communications\Runtime\TemplateRelationModels;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TemplateRelationModels::class, TemplateRelationModelsResolver::class);
    }

    public function boot(): void
    {
        Gate::policy(CommunicationTemplate::class, CommunicationTemplatePolicy::class);
    }
}
