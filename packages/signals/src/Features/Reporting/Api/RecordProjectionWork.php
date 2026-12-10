<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Api;

use Carbon\CarbonImmutable;

interface RecordProjectionWork
{
    public function append(string $eventId, string $propertyId, ?string $ownerType, ?string $ownerId, CarbonImmutable $occurredAt, ?CarbonImmutable $sessionStartedAt): void;
}
