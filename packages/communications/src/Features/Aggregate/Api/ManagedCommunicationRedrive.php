<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

use Carbon\CarbonImmutable;

interface ManagedCommunicationRedrive
{
    public function claim(string $communicationId, CarbonImmutable $now, int $stalledMinutes): bool;
}
