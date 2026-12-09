<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\Snapshots;

use AIArmada\FilamentContacting\Features\Snapshots\EntryPoints\Filament\Resources\ContactSnapshotResource;
use AIArmada\FilamentContacting\Features\Snapshots\Policies\ContactSnapshotPolicy;
use AIArmada\FilamentContacting\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy(ContactSnapshotResource::getModel(), ContactSnapshotPolicy::class);
    }
}
