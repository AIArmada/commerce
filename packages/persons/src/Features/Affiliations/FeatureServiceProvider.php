<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations;

use AIArmada\Persons\Features\Affiliations\Actions\DeletePersonAffiliations;
use AIArmada\Persons\Features\Affiliations\Api\PersonAffiliationsCleaner;
use AIArmada\Persons\Features\Affiliations\Queries\AffiliationRelationModelResolver;
use AIArmada\Persons\Runtime\AffiliationRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(AffiliationRelationModel::class, AffiliationRelationModelResolver::class);
        $app->bind(PersonAffiliationsCleaner::class, DeletePersonAffiliations::class);
    }
}
