<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\Snapshots\Queries;

use AIArmada\Contacting\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;

final readonly class EloquentSnapshotsApi implements SnapshotsApi
{
    public function contactSnapshotModelClass(): string
    {
        return ContactSnapshot::class;
    }
}
