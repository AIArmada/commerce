<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Upline;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\UplineApi::class, Actions\UplineGateway::class);
        $app->bind(Api\RankQualificationApi::class, Actions\QualifyAffiliateRank::class);
        $app->bind(Api\RankAdministration::class, Actions\AdministerRank::class);
        $app->bind(Api\RankDirectory::class, Queries\ReadRankDirectory::class);
        $app->bind(Api\RankAssignmentGuard::class, Queries\AssertRankAssignable::class);
        $app->bind(Api\RankHistoryRemovalGuard::class, Queries\AssertNoRankHistory::class);
    }
}
