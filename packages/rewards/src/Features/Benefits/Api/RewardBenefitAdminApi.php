<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Api;

use Carbon\CarbonImmutable;

interface RewardBenefitAdminApi
{
    public function benefitItemModelClass(): string;

    public function benefitGrantModelClass(): string;

    public function stockBucketTable(): string;

    /**
     * @param  list<string>  $conditions
     * @param  array<string, mixed>|null  $fulfillmentConfig
     */
    public function createBenefitItem(string $programId, string $benefitKey, string $title, array $conditions, ?int $costPoints, ?string $costUnit, bool $directEntitlement, int $capacity, string $actorType, ?string $actorId, string $actorRole, ?CarbonImmutable $expiresAt, ?array $fulfillmentConfig): string;

    public function retireBenefitItem(string $itemId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    /** @param array<string, mixed> $handoffEvidence */
    public function fulfillGrant(string $grantId, array $handoffEvidence, string $actorType, ?string $actorId, string $actorRole): void;

    /** @param array<string, mixed> $useEvidence */
    public function consumeGrant(string $grantId, array $useEvidence, string $actorType, ?string $actorId, string $actorRole): void;

    public function cancelGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    public function recordGrantRecall(string $grantId, string $recallReference, string $actorType, ?string $actorId, string $actorRole): void;

    public function revokeGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    public function expireGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole): void;
}
