<?php

declare(strict_types=1);

namespace AIArmada\Communications\Integrations\Activitylog;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Communications\Contracts\CommunicationAuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Throwable;

final class ActivitylogCommunicationAuditRecorder implements CommunicationAuditRecorder
{
    private string $logName;

    private const ACTION_MAP = [
        'manual_retry' => 'communication.manual_retry',
        'cancel' => 'communication.cancel',
        'suppression_create' => 'communication.suppression_create',
        'suppression_lift' => 'communication.suppression_lift',
        'payload_redact' => 'communication.payload_redact',
        'webhook_replay' => 'communication.webhook_replay',
    ];

    public function __construct(?string $logName = null)
    {
        $this->logName = $logName ?? 'communications';
    }

    /** @param array<string, mixed> $metadata */
    public function recordManualRetry(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('manual_retry', 'Communication manually retried', [
            'communication_id' => $communicationId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $metadata */
    public function recordCancel(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('cancel', 'Communication cancelled', [
            'communication_id' => $communicationId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $metadata */
    public function recordSuppressionCreate(
        string $suppressionId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('suppression_create', 'Suppression created', [
            'suppression_id' => $suppressionId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $metadata */
    public function recordSuppressionLift(
        string $suppressionId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('suppression_lift', 'Suppression lifted', [
            'suppression_id' => $suppressionId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $metadata */
    public function recordPayloadRedact(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('payload_redact', 'Communication payload redacted', [
            'communication_id' => $communicationId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $metadata */
    public function recordWebhookReplay(
        string $communicationId,
        ?string $actorType,
        ?string $actorId,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        $this->writeLog('webhook_replay', 'Webhook replayed', [
            'communication_id' => $communicationId,
            'reason' => $reason,
            'metadata' => $metadata,
        ], $actorType, $actorId);
    }

    /** @param array<string, mixed> $extra */
    private function writeLog(
        string $action,
        string $description,
        array $extra,
        ?string $actorType,
        ?string $actorId,
    ): void {
        if (! class_exists(ActivitylogServiceProvider::class)) {
            return;
        }

        $logger = activity($this->logName)
            ->withProperties($this->buildContext($action, $actorType, $actorId, $extra))
            ->event(self::ACTION_MAP[$action]);

        $actor = $this->resolveActor($actorType, $actorId);

        if ($actor instanceof Model) {
            $logger->causedBy($actor);
        }

        $logger->log($description);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function buildContext(string $action, ?string $actorType, ?string $actorId, array $extra = []): array
    {
        return array_merge([
            'action' => $action,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'timestamp' => CarbonImmutable::now()->toIso8601String(),
        ], $extra);
    }

    private function resolveActor(?string $actorType, ?string $actorId): ?Model
    {
        if ($actorType === null || $actorType === '' || $actorId === null || $actorId === '') {
            return null;
        }

        try {
            return EloquentRecordReference::resolve(new RecordReference($actorType, $actorId));
        } catch (Throwable) {
            return null;
        }
    }
}
