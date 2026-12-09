<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Contracts;

use AIArmada\Referrals\Data\ReferralRewardSourceFact;

interface ReferralRewardsPointsPort
{
    public function entitlementsAvailable(): bool;

    public function sourceReaderAvailable(): bool;

    public function connectionName(): string;

    public function readSourceFact(string $businessKey): ?ReferralRewardSourceFact;

    public function evaluatePoints(string $businessKey, string $recipientType, string $recipientId, string $role, ?string $familyKey, ?int $expectedPoints): void;

    /** @param array<string, mixed> $evidence */
    public function reversePoints(string $businessKey, string $recipientType, string $recipientId, string $role, string $reason, array $evidence): void;
}
