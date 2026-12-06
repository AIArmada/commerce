<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

final readonly class TicketCommissionReversalResult
{
    public function __construct(
        public ?string $reversalId = null,
        public ?string $deferredConversionId = null,
        public ?string $orderId = null,
    ) {}
}
