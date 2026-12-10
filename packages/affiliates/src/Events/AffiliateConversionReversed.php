<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class AffiliateConversionReversed
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly ?string $origin,
        public readonly ?string $sourceRef,
        public readonly ?string $externalReference,
        public readonly string $reason,
        public readonly string $eventType = 'purchase',
    ) {}
}
