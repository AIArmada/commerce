<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning;

use AIArmada\Docs\Contracts\DocumentVersions;
use AIArmada\Docs\Features\Versioning\Actions\DocumentVersionOperations;
use AIArmada\Docs\Features\Versioning\Queries\VersionRelationModelResolver;
use AIArmada\Docs\Runtime\VersionRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(DocumentVersions::class, DocumentVersionOperations::class);
        $app->bind(VersionRelationModel::class, VersionRelationModelResolver::class);
    }
}
