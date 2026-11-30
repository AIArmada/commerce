<?php

declare(strict_types=1);

namespace AIArmada\Communications\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class DeliveryFailed
{
    use Dispatchable;

    public function __construct(
        public readonly string $deliveryId,
        public readonly string $communicationId,
        public readonly ?string $ownerType,
        public readonly ?string $ownerId,
        public readonly ?string $failureCode = null,
        public readonly ?string $failureMessage = null,
    ) {}
}
