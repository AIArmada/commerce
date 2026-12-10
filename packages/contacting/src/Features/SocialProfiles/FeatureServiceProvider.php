<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles;

use AIArmada\Contacting\Contracts\SocialProfileNormalizer;
use AIArmada\Contacting\Features\SocialProfiles\Actions\NormalizeSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Api\ReadsSocialProfileSnapshotSources;
use AIArmada\Contacting\Features\SocialProfiles\Queries\ReadSocialProfileSnapshotSourcesQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsSocialProfileSnapshotSources::class, ReadSocialProfileSnapshotSourcesQuery::class);
        $app->bind(SocialProfileNormalizer::class, NormalizeSocialProfileAction::class);
    }
}
