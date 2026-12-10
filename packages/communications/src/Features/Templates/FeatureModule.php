<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates;

use AIArmada\Communications\Features\Templates\Api\TemplatesApi;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;
use AIArmada\Communications\Features\Templates\Policies\CommunicationTemplatePolicy;
use AIArmada\Communications\Features\Templates\Queries\EloquentTemplatesApi;
use AIArmada\Communications\Features\Templates\Queries\TemplateRelationModelsResolver;
use AIArmada\Communications\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Communications\Runtime\TemplateRelationModels;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(TemplateRelationModels::class, TemplateRelationModelsResolver::class);
        $app->bind(TemplatesApi::class, EloquentTemplatesApi::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(CommunicationTemplate::class, CommunicationTemplatePolicy::class);
    }
}
