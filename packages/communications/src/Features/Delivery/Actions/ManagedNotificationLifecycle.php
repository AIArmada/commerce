<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Communications\Contracts\CommunicationContextAware;
use AIArmada\Communications\Contracts\DeliveryFencing;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Data\ManagedCommunicationSnapshot;
use AIArmada\Communications\Data\ManagedDeliveryResolutionSnapshot;
use AIArmada\Communications\EntryPoints\Jobs\DispatchManagedNotificationJob;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Enums\RecipientRole;
use AIArmada\Communications\Exceptions\DuplicateCommunicationException;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Aggregate\Api\ManagedCommunicationRedrive;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManagedNotificationLifecycle
{
    public function __construct(
        private CommunicationCancellation $cancellation,
        private ManagedCommunicationRedrive $redrive,
        private DispatchManagedNotificationAction $dispatchNotification,
        private DeliveryFencing $deliveryFencing,
        private PersistDeliveryFencingAction $fencingPersistence,
    ) {}

    public function adoptOrDispatch(
        Model $recipient,
        Notification & CommunicationContextAware $notification,
        Notification & CommunicationContextAware $redrive,
        CommunicationContextData $context,
        CarbonImmutable $now,
        int $stalledMinutes,
    ): ?ManagedCommunicationSnapshot {
        $connection = $this->connection();

        if (! $recipient->exists || $recipient->getConnection() !== $connection || $stalledMinutes < 1 || $context->normalizedIdempotencyKey() === null) {
            throw new InvalidArgumentException('Managed dispatch requires a persisted recipient on the communication connection, a positive stall interval and an idempotency key.');
        }

        return $connection->transaction(function () use ($recipient, $notification, $redrive, $context, $now, $stalledMinutes): ?ManagedCommunicationSnapshot {
            try {
                $communication = $this->dispatchNotification->handleUnique(
                    $recipient,
                    $notification,
                    $context,
                );
            } catch (DuplicateCommunicationException) {
                $existingId = Communication::query()
                    ->forOwner()
                    ->where('idempotency_key', $context->normalizedIdempotencyKey())
                    ->value('id');

                if (! is_string($existingId) || $existingId === '') {
                    return null;
                }

                $locked = $this->lockAggregate($existingId);

                if ($locked === null || $locked['deliveries']->isEmpty()) {
                    return null;
                }

                if ($locked['communication']->category->value !== $context->category
                    || $locked['communication']->purpose !== $context->purpose
                    || $locked['communication']->subject_type !== $context->subjectType
                    || $locked['communication']->subject_id !== $context->subjectId
                ) {
                    throw new InvalidArgumentException('Managed communication idempotency key belongs to a different communication context.');
                }

                $recipientIds = $locked['communication']->recipients()
                    ->forOwner()
                    ->where('recipient_type', $recipient->getMorphClass())
                    ->where('recipient_id', (string) $recipient->getKey())
                    ->where('role', RecipientRole::To->value)
                    ->pluck('id')
                    ->map(static fn ($id): string => (string) $id)
                    ->all();

                if ($locked['deliveries']->contains(static fn (CommunicationDelivery $delivery): bool => ! in_array((string) $delivery->recipient_id, $recipientIds, true))) {
                    throw new InvalidArgumentException('Managed communication idempotency key belongs to a different recipient.');
                }

                $snapshot = $locked['snapshot'];

                if ($snapshot->allPreSend
                    && $snapshot->queuedAt instanceof CarbonImmutable
                    && $snapshot->queuedAt->addMinutes($stalledMinutes)->lessThan($now)
                    && $this->redrive->claim($existingId, $now, $stalledMinutes)
                ) {
                    $notification = $redrive;
                    $deliveryIdsByChannel = [];

                    foreach ($locked['deliveries'] as $delivery) {
                        $deliveryIdsByChannel[(string) $delivery->channel] = (string) $delivery->getKey();
                    }

                    $owner = OwnerTupleParser::fromRow($locked['communication'], OwnerTupleColumns::forModelClass(Communication::class));

                    $notification->withCommunicationContext(
                        (string) $locked['communication']->getKey(),
                        $deliveryIdsByChannel,
                        $owner->owner_type,
                        $owner->owner_id === null ? null : (string) $owner->owner_id,
                    );

                    DispatchManagedNotificationJob::dispatch(
                        notifiable: $recipient,
                        notification: $notification,
                        channels: array_keys($deliveryIdsByChannel),
                        ownerType: $owner->owner_type,
                        ownerId: $owner->owner_id,
                        ownerIsGlobal: $owner->isExplicitGlobal(),
                    )->afterCommit();

                    $snapshot = new ManagedCommunicationSnapshot(
                        communicationId: $snapshot->communicationId,
                        queuedAt: $now,
                        channelStatuses: $snapshot->channelStatuses,
                        hasDelivered: $snapshot->hasDelivered,
                        hasInFlight: $snapshot->hasInFlight,
                        hasAmbiguous: $snapshot->hasAmbiguous,
                        allPreSend: $snapshot->allPreSend,
                    );
                }

                return $snapshot;
            }

            $created = $this->lockAggregate((string) $communication->getKey());

            return $created !== null && $created['deliveries']->isNotEmpty()
                ? $created['snapshot']
                : null;
        });
    }

    public function snapshot(string $communicationId): ?ManagedCommunicationSnapshot
    {
        return $this->connection()->transaction(fn (): ?ManagedCommunicationSnapshot => $this->lockAggregate($communicationId)['snapshot'] ?? null);
    }

    public function cancelBeforeSend(string $communicationId, string $reason): bool
    {
        return $this->connection()->transaction(function () use ($communicationId, $reason): bool {
            $locked = $this->lockAggregate($communicationId);

            if ($locked === null) {
                return false;
            }

            if ($locked['snapshot']->hasDelivered) {
                throw new InvalidArgumentException('Communication already delivered on at least one channel; cancellation is closed.');
            }

            if ($locked['snapshot']->hasAmbiguous) {
                throw new InvalidArgumentException('Communication delivery is in flight; reconcile first.');
            }

            $this->cancellation->cancel($communicationId, $reason);

            return true;
        });
    }

    public function resolveAmbiguousExternalDelivery(
        string $deliveryId,
        string $decision,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?string $providerMessageId = null,
        ?string $reason = null,
        string $auditKey = 'external_delivery_resolution',
    ): ManagedDeliveryResolutionSnapshot {
        if ($auditKey === '' || $auditKey === PersistDeliveryFencingAction::metadataKey()) {
            throw new InvalidArgumentException('Resolution audit key must not replace the attempt fence.');
        }

        if (! in_array($decision, ['sent', 'failed'], true)) {
            throw new InvalidArgumentException('Ambiguity decision must be sent or failed.');
        }

        if ($decision === 'sent') {
            if ($providerMessageId === null || $providerMessageId === '' || mb_strlen($providerMessageId) > 191) {
                throw new InvalidArgumentException('Resolving ambiguity as sent requires the observed provider message id (1..191 characters).');
            }
        } elseif ($reason === null || $reason === '' || mb_strlen($reason) > 191) {
            throw new InvalidArgumentException('Resolving ambiguity as failed requires a reason (1..191 characters).');
        }

        $communicationId = CommunicationDelivery::query()->forOwner()->whereKey($deliveryId)->value('communication_id');

        if (! is_string($communicationId) || $communicationId === '') {
            throw new InvalidArgumentException('Unknown delivery.');
        }

        return $this->connection()->transaction(function () use (
            $communicationId,
            $deliveryId,
            $decision,
            $actorType,
            $actorId,
            $actorRole,
            $providerMessageId,
            $reason,
            $auditKey,
        ): ManagedDeliveryResolutionSnapshot {
            $locked = $this->lockAggregate($communicationId);

            if ($locked === null) {
                throw new InvalidArgumentException('Unknown delivery.');
            }

            $delivery = $locked['deliveries']->first(
                static fn (CommunicationDelivery $candidate): bool => (string) $candidate->getKey() === $deliveryId,
            );

            if (! $delivery instanceof CommunicationDelivery
                || (string) $delivery->communication_id !== $communicationId
            ) {
                throw new InvalidArgumentException('Unknown delivery.');
            }

            if ($delivery->status !== DeliveryStatus::Sending) {
                throw new InvalidArgumentException('Delivery is not ambiguously sending; only Sending with an unresolved attempt may resolve.');
            }

            $attempt = CommunicationAttempt::query()->forOwner()
                ->where('delivery_id', $deliveryId)
                ->whereNotNull('started_at')
                ->whereNull('responded_at')
                ->whereNull('failed_at')
                ->orderByDesc('attempt_number')
                ->lockForUpdate()
                ->first();

            if (! $attempt instanceof CommunicationAttempt
                || (int) $attempt->attempt_number !== (int) $delivery->attempt_count
            ) {
                throw new InvalidArgumentException('Delivery carries no unresolved owning attempt; nothing ambiguous to resolve.');
            }

            $attemptId = (string) $attempt->getKey();
            $applied = $decision === 'sent'
                ? $this->deliveryFencing->recordExternalSent($communicationId, $deliveryId, $attemptId, [
                    'provider_message_id' => (string) $providerMessageId,
                ])
                : $this->deliveryFencing->recordExternalFailure(
                    $communicationId,
                    $deliveryId,
                    $attemptId,
                    (string) $reason,
                    'operator-resolved',
                );

            if (! $applied) {
                throw new InvalidArgumentException('Ambiguity fencing refused; the delivery settled or changed under the lock.');
            }

            $resolvedAttempt = CommunicationAttempt::query()->forOwner()->whereKey($attemptId)->lockForUpdate()->first();

            if (! $resolvedAttempt instanceof CommunicationAttempt) {
                throw new RuntimeException('Resolved attempt disappeared during reconciliation.');
            }

            $metadata = is_array($resolvedAttempt->metadata) ? $resolvedAttempt->metadata : [];
            $metadata[$auditKey] = [
                'decision' => $decision,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_role' => $actorRole,
                'provider_message_id' => $decision === 'sent' ? (string) $providerMessageId : null,
                'reason' => $decision === 'failed' ? (string) $reason : null,
                'resolved_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ];
            $this->fencingPersistence->recordAttemptMetadata($resolvedAttempt, $metadata);

            $resolvedDelivery = $delivery->refresh();

            return new ManagedDeliveryResolutionSnapshot(
                deliveryId: (string) $resolvedDelivery->getKey(),
                status: $resolvedDelivery->status->value,
            );
        });
    }

    /**
     * @return array{
     *     communication: Communication,
     *     deliveries: Collection<int, CommunicationDelivery>,
     *     snapshot: ManagedCommunicationSnapshot
     * }|null
     */
    private function lockAggregate(string $communicationId): ?array
    {
        $communication = Communication::query()->forOwner()->whereKey($communicationId)->lockForUpdate()->first();

        if (! $communication instanceof Communication) {
            return null;
        }

        $deliveries = CommunicationDelivery::query()->forOwner()
            ->where('communication_id', $communicationId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $channelStatuses = [];
        $hasDelivered = false;
        $hasInFlight = false;
        $hasAmbiguous = false;
        $allPreSend = $deliveries->isNotEmpty();

        foreach ($deliveries as $delivery) {
            $status = $delivery->status;
            $channelStatuses[(string) $delivery->channel] = $status->value;
            $hasDelivered = $hasDelivered || $this->isDelivered($status);
            $hasInFlight = $hasInFlight || $this->isInFlight($status);
            $hasAmbiguous = $hasAmbiguous || $this->isAmbiguous($status);
            $allPreSend = $allPreSend && $this->isPreSend($status);
        }

        $queuedAt = $communication->queued_at ?? $communication->created_at;
        $queuedAt = $queuedAt instanceof DateTimeInterface
            ? CarbonImmutable::instance($queuedAt)
            : null;

        return [
            'communication' => $communication,
            'deliveries' => $deliveries,
            'snapshot' => new ManagedCommunicationSnapshot(
                communicationId: (string) $communication->getKey(),
                queuedAt: $queuedAt,
                channelStatuses: $channelStatuses,
                hasDelivered: $hasDelivered,
                hasInFlight: $hasInFlight,
                hasAmbiguous: $hasAmbiguous,
                allPreSend: $allPreSend,
            ),
        ];
    }

    private function isPreSend(mixed $status): bool
    {
        return $status instanceof DeliveryStatus
            && in_array($status, [
                DeliveryStatus::Pending,
                DeliveryStatus::Scheduled,
                DeliveryStatus::Queued,
            ], true);
    }

    private function isDelivered(mixed $status): bool
    {
        return $status instanceof DeliveryStatus
            && in_array($status, [
                DeliveryStatus::Sent,
                DeliveryStatus::Received,
                DeliveryStatus::Delivered,
                DeliveryStatus::Opened,
                DeliveryStatus::Read,
                DeliveryStatus::Clicked,
                DeliveryStatus::Replied,
            ], true);
    }

    private function isInFlight(mixed $status): bool
    {
        return $status instanceof DeliveryStatus
            && in_array($status, [
                DeliveryStatus::Pending,
                DeliveryStatus::Scheduled,
                DeliveryStatus::Queued,
                DeliveryStatus::Sending,
                DeliveryStatus::Accepted,
            ], true);
    }

    private function isAmbiguous(mixed $status): bool
    {
        return $status instanceof DeliveryStatus
            && in_array($status, [DeliveryStatus::Sending, DeliveryStatus::Accepted], true);
    }

    private function connection(): ConnectionInterface
    {
        $communication = new Communication;
        $connection = $communication->getConnection();

        if ((new CommunicationDelivery)->getConnection() !== $connection
            || (new CommunicationAttempt)->getConnection() !== $connection
            || $communication->recipients()->getRelated()->getConnection() !== $connection
        ) {
            throw new RuntimeException('Managed communication aggregate must share one database connection.');
        }

        return $connection;
    }
}
