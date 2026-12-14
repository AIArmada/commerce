<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface PromotionCodeAdministration
{
    public function issue(string $affiliateId, string $programId, string $scopeReference, string $code, ?CarbonImmutable $startsAt = null, ?CarbonImmutable $endsAt = null): string;

    public function revoke(string $id, string $affiliateId, string $programId, string $scopeReference): void;

    public function assertProgramCanBeRemoved(string $programId, int $connectionIdentity): void;

    public function lockReference(string $id, string $affiliateId, string $programId, string $scopeReference, int $connectionIdentity): bool;

    public function isActive(string $id, string $affiliateId, string $programId, string $scopeReference, string $code, CarbonImmutable $at): bool;
}
