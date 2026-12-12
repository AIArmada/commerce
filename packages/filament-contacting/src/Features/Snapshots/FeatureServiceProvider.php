<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\Snapshots;

use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use AIArmada\FilamentContacting\Contracts\AdminPanelContribution;
use AIArmada\FilamentContacting\Features\Snapshots\Policies\ContactSnapshotPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(ContactSnapshot::class, ContactSnapshotPolicy::class);
    }
}
