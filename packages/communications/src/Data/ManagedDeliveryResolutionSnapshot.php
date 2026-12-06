<?php

declare(strict_types=1);

namespace AIArmada\Communications\Data;

final readonly class ManagedDeliveryResolutionSnapshot
{
    public function __construct(
        public string $deliveryId,
        public string $status,
    ) {}
}
