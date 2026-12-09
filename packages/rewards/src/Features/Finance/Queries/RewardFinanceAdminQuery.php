<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Queries;

use AIArmada\Rewards\Features\Finance\Actions\ApproveRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\CancelRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ReconcileRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Actions\RejectRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetBucket;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;

final readonly class RewardFinanceAdminQuery implements RewardFinanceAdminApi
{
    public function __construct(
        private RecordRewardFundingSourceAction $recordFundingSource,
        private RecordRewardFundingAction $recordFunding,
        private VerifyRewardPayeeAction $verifyPayee,
        private RejectRewardPayeeAction $rejectPayee,
        private RequestRewardPayoutAction $requestPayout,
        private ApproveRewardPayoutAction $approvePayout,
        private SubmitRewardPayoutAction $submitPayout,
        private ConfirmRewardPayoutAction $confirmPayout,
        private ReconcileRewardPayoutAction $reconcilePayout,
        private CancelRewardPayoutAction $cancelPayout,
    ) {}

    public function fundingEntryModelClass(): string
    {
        return RewardFundingEntry::class;
    }

    public function fundingSourceModelClass(): string
    {
        return RewardFundingSource::class;
    }

    public function payeeModelClass(): string
    {
        return RewardPayee::class;
    }

    public function payoutRequestModelClass(): string
    {
        return RewardPayoutRequest::class;
    }

    public function budgetBucketTable(): string
    {
        return (new RewardBudgetBucket)->getTable();
    }

    public function recordFundingSource(string $sourceRef, string $currency, int $amountMinor, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void
    {
        $this->recordFundingSource->handle($sourceRef, $currency, $amountMinor, $actorType, $actorId, $actorRole, $evidence);
    }

    public function recordFunding(string $programId, string $currency, int $amountMinor, string $sourceRef, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void
    {
        $this->recordFunding->handle($programId, $currency, $amountMinor, $sourceRef, $actorType, $actorId, $actorRole, $evidence);
    }

    public function verifyPayee(string $recipientType, string $recipientId, string $method, string $accountRef, string $accountDisplay, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void
    {
        $this->verifyPayee->handle($recipientType, $recipientId, $method, $accountRef, $accountDisplay, $actorType, $actorId, $actorRole, $evidence);
    }

    public function rejectPayee(string $payeeId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $payee = RewardPayee::query()->findOrFail($payeeId);

        $this->rejectPayee->handle($payee, $actorType, $actorId, $actorRole, $reason);
    }

    public function requestPayout(string $awardId, string $payeeId, string $processor, string $feePayer, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->requestPayout->handle($awardId, $payeeId, $processor, $feePayer, $actorType, $actorId, $actorRole);
    }

    public function approvePayout(string $requestId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->approvePayout->handle($requestId, $actorType, $actorId, $actorRole, $reason);
    }

    public function submitPayout(string $requestId, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->submitPayout->handle($requestId, $actorType, $actorId, $actorRole);
    }

    public function confirmPayout(string $requestId, array $transferEvidence, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->confirmPayout->handle($requestId, $transferEvidence, $actorType, $actorId, $actorRole);
    }

    public function reconcilePayout(string $requestId, string $actorType, ?string $actorId, string $actorRole): void
    {
        $this->reconcilePayout->handle($requestId, $actorType, $actorId, $actorRole);
    }

    public function cancelPayout(string $requestId, string $actorType, ?string $actorId, string $actorRole, string $reason): void
    {
        $this->cancelPayout->handle($requestId, $actorType, $actorId, $actorRole, $reason);
    }
}
