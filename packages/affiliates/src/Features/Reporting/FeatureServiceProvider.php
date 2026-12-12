<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Reporting;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\ReportingApi::class, Queries\AffiliateReportQuery::class);
        $app->bind(Api\VoucherReportingReader::class, Queries\VoucherReportingQuery::class);
        $app->bind(Api\CohortApi::class, Queries\CohortQuery::class);
        $app->bind(Api\DailyStatsReader::class, Queries\DailyStatsQuery::class);
        $app->bind(Api\DailyStatsWriter::class, Actions\AggregateDailyStats::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_daily_stat' => Models\AffiliateDailyStat::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntryPoints\Commands\AggregateDailyStatsCommand::class,
            ]);
        }
    }
}
