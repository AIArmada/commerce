<?php

declare(strict_types=1);

namespace AIArmada\Communications\Drivers\Audit;

use AIArmada\Communications\Contracts\CommunicationAuditRecorder;

final class NullCommunicationAuditRecorder implements CommunicationAuditRecorder
{
    /** @param array<string, mixed> $metadata */
    public function recordManualRetry(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}

    /** @param array<string, mixed> $metadata */
    public function recordCancel(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}

    /** @param array<string, mixed> $metadata */
    public function recordSuppressionCreate(
        string $suppressionId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}

    /** @param array<string, mixed> $metadata */
    public function recordSuppressionLift(
        string $suppressionId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}

    /** @param array<string, mixed> $metadata */
    public function recordPayloadRedact(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}

    /** @param array<string, mixed> $metadata */
    public function recordWebhookReplay(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {}
}
