<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles;

use AIArmada\Persons\Features\Titles\Actions\DeletePersonTitles;
use AIArmada\Persons\Features\Titles\Api\PersonTitlesCleaner;
use AIArmada\Persons\Features\Titles\Queries\FormatPersonTitleName;
use AIArmada\Persons\Features\Titles\Queries\TitleRelationModelResolver;
use AIArmada\Persons\Runtime\PersonTitleFormatting;
use AIArmada\Persons\Runtime\TitleRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(TitleRelationModel::class, TitleRelationModelResolver::class);
        $app->bind(PersonTitlesCleaner::class, DeletePersonTitles::class);
        $app->bind(PersonTitleFormatting::class, FormatPersonTitleName::class);
    }
}
