<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Api;

interface RewardFinanceAdminApi
{
    public function fundingEntryModelClass(): string;

    public function fundingSourceModelClass(): string;

    public function payeeModelClass(): string;

    public function payoutRequestModelClass(): string;

    public function budgetBucketTable(): string;

    /** @param array<string, mixed>|null $evidence */
    public function recordFundingSource(string $sourceRef, string $currency, int $amountMinor, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void;

    /** @param array<string, mixed>|null $evidence */
    public function recordFunding(string $programId, string $currency, int $amountMinor, string $sourceRef, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void;

    /** @param array<string, mixed>|null $evidence */
    public function verifyPayee(string $recipientType, string $recipientId, string $method, string $accountRef, string $accountDisplay, string $actorType, ?string $actorId, string $actorRole, ?array $evidence): void;

    public function rejectPayee(string $payeeId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    public function requestPayout(string $awardId, string $payeeId, string $processor, string $feePayer, string $actorType, ?string $actorId, string $actorRole): void;

    public function approvePayout(string $requestId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    public function submitPayout(string $requestId, string $actorType, ?string $actorId, string $actorRole): void;

    /** @param array<string, mixed> $transferEvidence */
    public function confirmPayout(string $requestId, array $transferEvidence, string $actorType, ?string $actorId, string $actorRole): void;

    public function reconcilePayout(string $requestId, string $actorType, ?string $actorId, string $actorRole): void;

    public function cancelPayout(string $requestId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;
}
