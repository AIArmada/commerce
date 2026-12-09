<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Api;

use AIArmada\Rewards\Data\RewardPreviewResult;
use Carbon\CarbonImmutable;

interface RewardAwardAdminApi
{
    public function awardModelClass(): string;

    public function appealModelClass(): string;

    public function recoveryModelClass(): string;

    /** @param array<string, mixed>|null $evidence */
    public function transitionAward(string $awardId, string $to, string $actorType, ?string $actorId, string $actorRole, string $reason, ?array $evidence = null): void;

    public function dismissFraud(string $awardId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    public function reverseFulfillment(string $awardId, string $actorType, ?string $actorId, string $actorRole, string $reason): int;

    public function advanceAppeal(string $appealId, string $to, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    /** @param array<string, mixed> $recoveryEvidence */
    public function settleRecovery(string $recoveryId, array $recoveryEvidence, string $actorType, ?string $actorId, string $actorRole): void;

    public function writeOffRecovery(string $recoveryId, string $actorType, ?string $actorId, string $actorRole, string $reason): void;

    /** @param array<string, mixed> $fixture */
    public function previewQualification(string $programId, string $component, array $fixture, CarbonImmutable $decisionTime): RewardPreviewResult;
}
