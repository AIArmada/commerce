<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps;

use AIArmada\Addressing\Contracts\ResolutionGapCuration;
use AIArmada\Addressing\Contracts\ResolutionGapReporter;
use AIArmada\Addressing\Features\ResolutionGaps\Actions\CurateResolutionGapAction;
use AIArmada\Addressing\Features\ResolutionGaps\Actions\ReportResolutionGapAction;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ExportResolutionGapAliasesCommand;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ReportResolutionGapsCommand;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(ResolutionGapReporter::class, ReportResolutionGapAction::class);
        $app->singleton(ResolutionGapCuration::class, CurateResolutionGapAction::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ExportResolutionGapAliasesCommand::class,
                ReportResolutionGapsCommand::class,
            ]);
        }
    }
}
