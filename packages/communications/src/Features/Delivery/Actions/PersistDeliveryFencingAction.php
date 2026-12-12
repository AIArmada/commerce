<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Contracts\CommunicationRecorder;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Persists fenced delivery transitions inside the caller's existing row locks
 * and transaction, without placing network I/O inside a database transaction.
 */
final readonly class PersistDeliveryFencingAction
{
    public function __construct(private CommunicationRecorder $recorder) {}

    /** @param array<string, mixed> $frozen */
    public function recordFrozenAttempt(CommunicationAttempt $attempt, array $frozen): void
    {
        $metadata = is_array($attempt->metadata) ? $attempt->metadata : [];
        $metadata[self::metadataKey()] = $frozen;
        $attempt->metadata = $metadata;
        if (! $attempt->save()) {
            throw new RuntimeException('Attempt persistence was cancelled.');
        }
    }

    /** @param array<string, mixed> $metadata */
    public function recordAttemptMetadata(CommunicationAttempt $attempt, array $metadata): void
    {
        $attempt->metadata = $metadata;
        if (! $attempt->save()) {
            throw new RuntimeException('Attempt persistence was cancelled.');
        }
    }

    public function recordFailure(CommunicationAttempt $attempt, string $message, ?string $code): void
    {
        $attempt->failed_at = CarbonImmutable::now();
        $attempt->failure_code = $code;
        $attempt->failure_message = mb_substr($message, 0, 2000);
        if (! $attempt->save()) {
            throw new RuntimeException('Attempt persistence was cancelled.');
        }
    }

    /** @param array<string, mixed> $result */
    public function markSent(string $communicationId, string $deliveryId, array $result): void
    {
        $this->recorder->markSent($communicationId, $deliveryId, $result);
    }

    public function markFailed(string $communicationId, string $deliveryId, string $message): void
    {
        $this->recorder->markFailed($communicationId, $deliveryId, $message);
    }

    public function restoreCancelled(CommunicationDelivery $delivery, Communication $communication): void
    {
        if ($delivery->status !== DeliveryStatus::Cancelled) {
            $delivery->status = DeliveryStatus::Cancelled;
            if (! $delivery->save()) {
                throw new RuntimeException('Delivery cancellation restoration was cancelled.');
            }
        }

        app(CommunicationCancellation::class)->restoreCancelledStatus($communication);
    }

    public function restoreSettledDelivery(CommunicationDelivery $delivery, DeliveryStatus $status): void
    {
        $delivery->status = $status;
        $delivery->save();
    }

    public static function metadataKey(): string
    {
        $configured = config('communications.fencing.attempt_metadata_key', 'delivery_fence');

        return is_string($configured) && mb_trim($configured) !== '' ? mb_trim($configured) : 'delivery_fence';
    }
}
