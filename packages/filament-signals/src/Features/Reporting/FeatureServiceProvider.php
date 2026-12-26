<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting;

use AIArmada\FilamentSignals\Contracts\AdminPanelContribution;
use AIArmada\FilamentSignals\Contracts\WorkspaceNavigation;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Policies\SavedSignalReportPolicy;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WorkspaceNavigation::class, Support\SignalsNavigation::class);
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(SavedSignalReport::class, SavedSignalReportPolicy::class);
    }
}
