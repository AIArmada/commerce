<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Upline;

use AIArmada\Affiliates\Features\Upline\EntryPoints\Console\ProcessRankUpgradesCommand;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\UplineApi::class, Actions\UplineGateway::class);
        $app->bind(Api\RankQualificationApi::class, Actions\QualifyAffiliateRank::class);
        $app->bind(Api\RankAdministration::class, Actions\AdministerRank::class);
        $app->bind(Api\RankDirectory::class, Queries\ReadRankDirectory::class);
        $app->bind(Api\RankAssignmentGuard::class, Queries\AssertRankAssignable::class);
        $app->bind(Api\RankHistoryRemovalGuard::class, Queries\AssertNoRankHistory::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                ProcessRankUpgradesCommand::class,
            ]);
        });

        Relation::morphMap([
            'affiliate_rank' => Models\AffiliateRank::class,
            'affiliate_rank_history' => Models\AffiliateRankHistory::class,
            'affiliate_upline' => Models\AffiliateUpline::class,
        ], true);
    }
}
