<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;

final readonly class AppendProjectionWork implements RecordProjectionWork
{
    public function append(string $eventId, string $propertyId, ?string $ownerType, ?string $ownerId, CarbonImmutable $occurredAt, ?CarbonImmutable $sessionStartedAt): void
    {
        $now = CarbonImmutable::now();

        SignalProjectionWork::query()->insertOrIgnore([
            'id' => $eventId,
            'tracked_property_id' => $propertyId,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'occurred_at' => $occurredAt->utc(),
            'session_started_at' => $sessionStartedAt?->utc(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
