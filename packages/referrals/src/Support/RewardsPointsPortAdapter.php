<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Support;

use AIArmada\Referrals\Contracts\ReferralRewardsPointsPort;
use AIArmada\Referrals\Data\ReferralRewardSourceFact;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Features\Entitlements\Api\RewardPointsEntitlementApi;

final class RewardsPointsPortAdapter implements ReferralRewardsPointsPort
{
    public function entitlementsAvailable(): bool
    {
        return interface_exists(RewardPointsEntitlementApi::class) && app()->bound(RewardPointsEntitlementApi::class);
    }

    public function sourceReaderAvailable(): bool
    {
        return interface_exists(RewardPointsEntitlementApi::class)
            && interface_exists(RewardSourceFactReader::class)
            && class_exists(RewardSourceFact::class);
    }

    public function connectionName(): string
    {
        return $this->entitlementsAvailable() ? app(RewardPointsEntitlementApi::class)->connectionName() : '';
    }

    public function readSourceFact(string $businessKey): ?ReferralRewardSourceFact
    {
        $fact = app(RewardSourceFactReader::class)->read($businessKey);

        if (! $fact instanceof RewardSourceFact) {
            return null;
        }

        return new ReferralRewardSourceFact(
            sourceBusinessKey: $fact->sourceBusinessKey,
            outcome: $fact->outcome,
            isAttributed: $fact->isAttributed,
            isClaimedIdentity: $fact->isClaimedIdentity,
            isValid: $fact->isValid,
            isCancelled: $fact->isCancelled,
            actorId: $fact->actorId,
            sharerId: $fact->sharerId,
        );
    }

    public function evaluatePoints(string $businessKey, string $recipientType, string $recipientId, string $role, ?string $familyKey, ?int $expectedPoints): void
    {
        app(RewardPointsEntitlementApi::class)->evaluatePoints($businessKey, $recipientType, $recipientId, $role, $familyKey, $expectedPoints);
    }

    public function reversePoints(string $businessKey, string $recipientType, string $recipientId, string $role, string $reason, array $evidence): void
    {
        app(RewardPointsEntitlementApi::class)->reversePoints($businessKey, $recipientType, $recipientId, $role, $reason, $evidence);
    }
}
