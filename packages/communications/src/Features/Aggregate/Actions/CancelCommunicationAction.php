<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Events\CommunicationCancelled;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Delivery\Api\ScheduledDeliveryLifecycle;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use RuntimeException;

final class CancelCommunicationAction implements CommunicationCancellation
{
    public function __construct(private readonly ScheduledDeliveryLifecycle $deliveries) {}

    public function cancel(string $communicationId, ?string $reason = null): void
    {
        $this->handle($communicationId, $reason);
    }

    public function restoreCancelledStatus(Communication $communication): void
    {
        if (! $communication->exists || $communication->getConnection()->transactionLevel() === 0) {
            throw new RuntimeException('Cancellation restoration requires a persisted, locked communication in a transaction.');
        }

        if (Communication::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Communication::class, (string) $communication->getKey());
        }

        if ($communication->status === CommunicationStatus::Cancelled) {
            if ($communication->cancelled_at !== null) {
                return;
            }

            $communication->cancelled_at = CarbonImmutable::now();

            if (! $communication->save()) {
                throw new RuntimeException('Communication cancellation restoration was cancelled.');
            }

            return;
        }

        $communication->status = CommunicationStatus::Cancelled;
        $communication->cancelled_at ??= CarbonImmutable::now();

        if (! $communication->save()) {
            throw new RuntimeException('Communication cancellation restoration was cancelled.');
        }
    }

    public function handle(string $communicationId, ?string $reason = null): Communication
    {
        $connection = (new Communication)->getConnection();

        [$communication, $changed] = $connection->transaction(function () use ($communicationId): array {
            $communication = Communication::query()->whereKey($communicationId)->lockForUpdate()->firstOrFail();

            if (Communication::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(Communication::class, $communicationId);
            }

            if ($communication->cancelled_at !== null || $communication->status === CommunicationStatus::Cancelled) {
                return [$communication, false];
            }

            $now = CarbonImmutable::now();
            $communication->status = CommunicationStatus::Cancelled;
            $communication->cancelled_at = $now;
            if (! $communication->save()) {
                throw new RuntimeException('Communication cancellation persistence was cancelled.');
            }

            $this->deliveries->cancel($communicationId, $now);

            return [$communication, true];
        }, attempts: 3);

        if (! $changed) {
            return $communication;
        }

        $owner = $communication->owner_type !== null || $communication->owner_id !== null
            ? OwnerContext::fromTypeAndId($communication->owner_type, $communication->owner_id)
            : null;

        $connection->afterCommit(function () use ($communication, $owner, $reason): void {
            if (Communication::ownerScopeConfig()->enabled) {
                OwnerContext::withOwner($owner, fn () => Event::dispatch(new CommunicationCancelled(
                    communicationId: $communication->id,
                    reason: $reason,
                )));

                return;
            }

            Event::dispatch(new CommunicationCancelled(
                communicationId: $communication->id,
                reason: $reason,
            ));
        });

        return $communication;
    }
}
