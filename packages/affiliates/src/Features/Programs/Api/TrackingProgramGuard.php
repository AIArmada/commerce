<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface TrackingProgramGuard
{
    public function assertReference(string $programId, int $connectionIdentity): void;

    public function lockForTracking(string $programId, int $connectionIdentity): void;

    public function lockEligibleForTracking(string $affiliateId, string $programId, int $connectionIdentity, CarbonImmutable $occurredAt, ?string $linkId = null): ?int;

    public function isEligibleForTracking(string $affiliateId, string $programId, CarbonImmutable $occurredAt, ?string $linkId = null): bool;
}
