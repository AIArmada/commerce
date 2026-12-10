<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Reporting;

use AIArmada\Affiliates\Features\Reporting\EntryPoints\Commands\AggregateDailyStatsCommand;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\ReportingApi::class, Queries\AffiliateReportQuery::class);
        $app->bind(Api\VoucherReportingReader::class, Queries\VoucherReportingQuery::class);
        $app->bind(Api\CohortApi::class, Queries\CohortQuery::class);
        $app->bind(Api\DailyStatsReader::class, Queries\DailyStatsQuery::class);
        $app->bind(Api\DailyStatsWriter::class, Actions\AggregateDailyStats::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                AggregateDailyStatsCommand::class,
            ]);
        });

        Relation::morphMap([
            'affiliate_daily_stat' => Models\AffiliateDailyStat::class,
        ], true);
    }
}
