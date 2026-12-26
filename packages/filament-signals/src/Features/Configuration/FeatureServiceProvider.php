<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration;

use AIArmada\FilamentSignals\Contracts\AdminPanelContribution;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalGoalPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalInteractionRulePolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalSegmentPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\TrackedPropertyPolicy;
use AIArmada\Signals\Features\Ingestion\Models\SignalInteractionRule;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $this->app->bind(Api\SignalGoalResourceAccess::class, Queries\SignalGoalResourceAuthorization::class);
        $this->app->bind(Api\TrackedPropertyResourceAccess::class, Queries\TrackedPropertyResourceAuthorization::class);
    }

    public function boot(): void
    {
        Gate::policy(SignalGoal::class, SignalGoalPolicy::class);
        Gate::policy(SignalSegment::class, SignalSegmentPolicy::class);
        Gate::policy(TrackedProperty::class, TrackedPropertyPolicy::class);
        Gate::policy(SignalInteractionRule::class, SignalInteractionRulePolicy::class);
    }
}
