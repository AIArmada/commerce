<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Queries;

use AIArmada\Rewards\Data\RewardPreviewResult;
use AIArmada\Rewards\Features\Entitlements\Actions\AdvanceRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\DismissRewardFraudAction;
use AIArmada\Rewards\Features\Entitlements\Actions\PreviewRewardQualificationAction;
use AIArmada\Rewards\Features\Entitlements\Actions\ReverseRewardFulfillmentAction;
use AIArmada\Rewards\Features\Entitlements\Actions\SettleRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Actions\WriteOffRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardAdminApi;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use Carbon\CarbonImmutable;

final readonly class RewardAwardAdminQuery implements RewardAwardAdminApi
{
    public function __construct(
        private TransitionRewardAwardAction $transitionAward,
        private DismissRewardFraudAction $dismissFraud,
        private ReverseRewardFulfillmentAction $reverseFulfillment,
        private AdvanceRewardAppealAction $advanceAppeal,
        private SettleRewardRecoveryAction $settleRecovery,
        private WriteOffRewardRecoveryAction $writeOffRecovery,
        private PreviewRewardQualificationAction $previewQualification,
    ) {}

    public function awardModelClass(): string
    {
        return RewardAward::class;
    }

    public function appealModelClass(): string
    {
        return RewardAppeal::class;
    }

    public function recoveryModelClass(): string
    {
        return RewardRecovery::class;
    }

    public function transitionAward(string $awardId, string $to, string $actorType, ?string $actorId, string $actorRole, string $reason, ?array $evidence = null): void
    {
        $this->transitionAward->handle($awardId, $to, $actorType, $actorId, $actorRole, $reason, $evidence);
    }

    public function dismissFraud(string $awardId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->dismissFraud->handle($awardId, $actorType, $actorId, $actorRole, $reason);
    }

    public function reverseFulfillment(string $awardId, string $actorType, ?string $actorId, string $actorRole, string $reason): int
    {
        $outcome = $this->reverseFulfillment->handle($awardId, $actorType, $actorId, $actorRole, $reason);

        return count($outcome['recovery_ids']);
    }

    public function advanceAppeal(string $appealId, string $to, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->advanceAppeal->handle($appealId, $to, $actorType, $actorId, $actorRole, $reason);
    }

    public function settleRecovery(string $recoveryId, array $recoveryEvidence, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->settleRecovery->handle($recoveryId, $recoveryEvidence, $actorType, $actorId, $actorRole);
    }

    public function writeOffRecovery(string $recoveryId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->writeOffRecovery->handle($recoveryId, $actorType, $actorId, $actorRole, $reason);
    }

    public function previewQualification(string $programId, string $component, array $fixture, CarbonImmutable $decisionTime): RewardPreviewResult
    {
        return $this->previewQualification->handle($programId, $component, $fixture, $decisionTime);
    }
}
