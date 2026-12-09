<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Api;

use Carbon\CarbonImmutable;

interface ScheduledDeliveryLifecycle
{
    public function queueDue(string $communicationId, CarbonImmutable $now): void;

    public function startQueued(string $communicationId): int;

    public function cancel(string $communicationId, CarbonImmutable $now): void;

    public function expire(string $communicationId): void;
}
