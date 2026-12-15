<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class ConversionEvidenceClaimChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $claimId,
        public ?string $ownerType,
        public ?string $ownerId,
        public string $scopeReference,
        public int $version,
        public string $action,
        public string $status,
    ) {}
}
