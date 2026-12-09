<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Api;

use Carbon\CarbonImmutable;

interface DeliveryRetention
{
    /** @return array{attempts: int, events: int} */
    public function prune(CarbonImmutable $before, bool $dryRun): array;
}
