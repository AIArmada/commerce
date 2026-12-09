<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class PaymentRefunded
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $provider,
        public readonly ?string $paymentId,
        public readonly ?string $relatedPaymentId,
        public readonly int $amount,
        public readonly string $currency,
        public readonly ?string $reference = null,
        public readonly array $metadata = [],
        public readonly array $payload = [],
    ) {}
}
