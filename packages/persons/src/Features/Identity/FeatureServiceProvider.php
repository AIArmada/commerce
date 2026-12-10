<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity;

use AIArmada\Persons\Features\Identity\Actions\CleanupPersonDependents;
use AIArmada\Persons\Features\Identity\Api\PersonDependentsCleaner;
use AIArmada\Persons\Features\Identity\Queries\PersonNameRelationModelResolver;
use AIArmada\Persons\Runtime\PersonNameRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(PersonNameRelationModel::class, PersonNameRelationModelResolver::class);
        $app->bind(PersonDependentsCleaner::class, CleanupPersonDependents::class);
    }
}
