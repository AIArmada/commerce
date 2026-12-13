<?php

declare(strict_types=1);

namespace AIArmada\Communications\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

final class DeliveryDelivered
{
    use Dispatchable;

    public function __construct(
        public readonly string $deliveryId,
        public readonly string $communicationId,
        public readonly ?string $ownerType,
        public readonly ?string $ownerId,
        public readonly CarbonImmutable $occurredAt,
    ) {}
}
