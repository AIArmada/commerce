<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface PromotionCodeAdministration
{
    public function issue(string $affiliateId, string $programId, string $scopeReference, string $code, ?CarbonImmutable $startsAt = null, ?CarbonImmutable $endsAt = null, ?string $grantId = null): string;

    public function issuePass(string $affiliateId, string $programId, string $scopeReference, CarbonImmutable $expiresAt, ?string $grantId = null): PromotionPass;

    public function resolvePass(string $programId, string $scopeReference, string $token, CarbonImmutable $at): ?PromotionPass;

    public function claimVerifiedRedemption(VerifiedPromotionRedemption $evidence, int $connectionIdentity, ?string $grantId = null): void;

    public function revoke(string $id, string $affiliateId, string $programId, string $scopeReference): void;

    public function assertProgramCanBeRemoved(string $programId, int $connectionIdentity): void;

    public function lockForConversion(string $id, string $affiliateId, string $programId, string $scopeReference, string $externalReference, string $eventType, int $revenueMinor, string $currency, CarbonImmutable $occurredAt, string $postingKey, int $connectionIdentity, ?string $grantId = null): bool;

    public function isActive(string $id, string $affiliateId, string $programId, string $scopeReference, string $code, CarbonImmutable $at, ?string $grantId = null): bool;
}
