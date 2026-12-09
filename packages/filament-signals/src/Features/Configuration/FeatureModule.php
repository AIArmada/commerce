<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration;

use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalGoalPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalInteractionRulePolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\SignalSegmentPolicy;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Policies\TrackedPropertyPolicy;
use AIArmada\FilamentSignals\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Signals\Features\Ingestion\Api\InteractionRuleAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Reporting\Api\GoalAdministration;
use AIArmada\Signals\Features\Reporting\Api\SegmentAdministration;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\TrackedPropertyResourceAccess::class, Queries\TrackedPropertyResourceAuthorization::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy($app->make(GoalAdministration::class)->goalModelClass(), SignalGoalPolicy::class);
        Gate::policy($app->make(SegmentAdministration::class)->segmentModelClass(), SignalSegmentPolicy::class);
        Gate::policy($app->make(PropertyAdministration::class)->trackedPropertyModelClass(), TrackedPropertyPolicy::class);
        Gate::policy($app->make(InteractionRuleAdministration::class)->interactionRuleModelClass(), SignalInteractionRulePolicy::class);
    }
}
