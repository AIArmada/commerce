<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\Snapshots;

use AIArmada\Contacting\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Contacting\Features\Snapshots\Queries\EloquentSnapshotsApi;
use AIArmada\Contacting\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(SnapshotsApi::class, EloquentSnapshotsApi::class);
    }

    public function boot(Application $app): void {}
}
