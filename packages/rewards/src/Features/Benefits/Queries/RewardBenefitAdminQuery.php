<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Queries;

use AIArmada\Rewards\Features\Benefits\Actions\CancelRewardBenefitGrantAction;
use AIArmada\Rewards\Features\Benefits\Actions\ConsumeRewardBenefitAction;
use AIArmada\Rewards\Features\Benefits\Actions\CreateRewardBenefitItemAction;
use AIArmada\Rewards\Features\Benefits\Actions\ExpireRewardBenefitGrantAction;
use AIArmada\Rewards\Features\Benefits\Actions\FulfillRewardBenefitAction;
use AIArmada\Rewards\Features\Benefits\Actions\RecordRewardBenefitRecallAction;
use AIArmada\Rewards\Features\Benefits\Actions\RetireRewardBenefitItemAction;
use AIArmada\Rewards\Features\Benefits\Actions\RevokeRewardBenefitGrantAction;
use AIArmada\Rewards\Features\Benefits\Api\RewardBenefitAdminApi;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitGrant;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitStockBucket;
use Carbon\CarbonImmutable;

final readonly class RewardBenefitAdminQuery implements RewardBenefitAdminApi
{
    public function __construct(
        private CreateRewardBenefitItemAction $createBenefitItem,
        private RetireRewardBenefitItemAction $retireBenefitItem,
        private FulfillRewardBenefitAction $fulfillGrant,
        private ConsumeRewardBenefitAction $consumeGrant,
        private CancelRewardBenefitGrantAction $cancelGrant,
        private RecordRewardBenefitRecallAction $recordGrantRecall,
        private RevokeRewardBenefitGrantAction $revokeGrant,
        private ExpireRewardBenefitGrantAction $expireGrant,
    ) {}

    public function benefitItemModelClass(): string
    {
        return RewardBenefitItem::class;
    }

    public function benefitGrantModelClass(): string
    {
        return RewardBenefitGrant::class;
    }

    public function stockBucketTable(): string
    {
        return (new RewardBenefitStockBucket)->getTable();
    }

    public function createBenefitItem(string $programId, string $benefitKey, string $title, array $conditions, ?int $costPoints, ?string $costUnit, bool $directEntitlement, int $capacity, string $actorType, ?string $actorId, string $actorRole, ?CarbonImmutable $expiresAt, ?array $fulfillmentConfig): string
    {
        $item = $this->createBenefitItem->handle($programId, $benefitKey, $title, $conditions, $costPoints, $costUnit, $directEntitlement, $capacity, $actorType, $actorId, $actorRole, $expiresAt, $fulfillmentConfig);

        return (string) $item->getKey();
    }

    public function retireBenefitItem(string $itemId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->retireBenefitItem->handle($itemId, $actorType, $actorId, $actorRole, $reason);
    }

    public function fulfillGrant(string $grantId, array $handoffEvidence, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->fulfillGrant->handle($grantId, $handoffEvidence, $actorType, $actorId, $actorRole);
    }

    public function consumeGrant(string $grantId, array $useEvidence, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->consumeGrant->handle($grantId, $useEvidence, $actorType, $actorId, $actorRole);
    }

    public function cancelGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->cancelGrant->handle($grantId, $actorType, $actorId, $actorRole, $reason);
    }

    public function recordGrantRecall(string $grantId, string $recallReference, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->recordGrantRecall->handle($grantId, $recallReference, $actorType, $actorId, $actorRole);
    }

    public function revokeGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->revokeGrant->handle($grantId, $actorType, $actorId, $actorRole, $reason);
    }

    public function expireGrant(string $grantId, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->expireGrant->handle($grantId, $actorType, $actorId, $actorRole);
    }
}
