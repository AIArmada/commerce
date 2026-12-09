<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps;

use AIArmada\Addressing\Contracts\ResolutionGapCuration;
use AIArmada\Addressing\Contracts\ResolutionGapReporter;
use AIArmada\Addressing\Features\ResolutionGaps\Actions\CurateResolutionGapAction;
use AIArmada\Addressing\Features\ResolutionGaps\Actions\ReportResolutionGapAction;
use AIArmada\Addressing\Features\ResolutionGaps\Api\ResolutionGapAdminApi;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ExportResolutionGapAliasesCommand;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ReportResolutionGapsCommand;
use AIArmada\Addressing\Features\ResolutionGaps\Queries\EloquentResolutionGapAdminApi;
use AIArmada\Addressing\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(ResolutionGapReporter::class, ReportResolutionGapAction::class);
        $app->singleton(ResolutionGapAdminApi::class, EloquentResolutionGapAdminApi::class);
        $app->singleton(ResolutionGapCuration::class, CurateResolutionGapAction::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                ExportResolutionGapAliasesCommand::class,
                ReportResolutionGapsCommand::class,
            ]);
        });
    }
}
