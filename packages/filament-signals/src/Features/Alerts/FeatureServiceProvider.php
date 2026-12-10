<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts;

use AIArmada\FilamentSignals\Features\Alerts\Api\AlertDashboardWidgets;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies\SignalAlertLogPolicy;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Policies\SignalAlertRulePolicy;
use AIArmada\FilamentSignals\Features\Alerts\Queries\AlertDashboardWidgetList;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentSignals\Features\Alerts\Extensions\AdminPanelContribution::class, \AIArmada\FilamentSignals\Contracts\AdminPanelContribution::class);

        $this->app->bind(AlertDashboardWidgets::class, AlertDashboardWidgetList::class);
    }

    public function boot(): void
    {
        Gate::policy(SignalAlertRule::class, SignalAlertRulePolicy::class);
        Gate::policy(SignalAlertLog::class, SignalAlertLogPolicy::class);
    }
}
