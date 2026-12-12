<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Templates;

use AIArmada\Docs\Contracts\DocumentTemplates;
use AIArmada\Docs\Features\Templates\Actions\ManageDocTemplates;
use AIArmada\Docs\Features\Templates\Queries\TemplateRelationModelResolver;
use AIArmada\Docs\Runtime\TemplateRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(DocumentTemplates::class, ManageDocTemplates::class);
        $app->bind(TemplateRelationModel::class, TemplateRelationModelResolver::class);
    }
}
