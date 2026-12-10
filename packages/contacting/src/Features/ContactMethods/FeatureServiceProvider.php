<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods;

use AIArmada\Contacting\Contracts\ContactMethodNormalizer;
use AIArmada\Contacting\Features\ContactMethods\Actions\NormalizeContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Api\ReadsContactMethodSnapshotSources;
use AIArmada\Contacting\Features\ContactMethods\Queries\ReadContactMethodSnapshotSourcesQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsContactMethodSnapshotSources::class, ReadContactMethodSnapshotSourcesQuery::class);
        $app->bind(ContactMethodNormalizer::class, NormalizeContactMethodAction::class);
    }
}
