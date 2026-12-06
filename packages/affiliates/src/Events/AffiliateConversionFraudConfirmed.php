<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Events;

use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final class AffiliateConversionFraudConfirmed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly FraudSignalReference $signal,
        public readonly AffiliateLifecycleReference $affiliate,
        public readonly ?string $attributionId,
        public readonly string $businessKeyDigest,
        public readonly ?string $externalReference,
    ) {}
}
