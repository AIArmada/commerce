<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Support;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Contracts\CommunicationStatusRecalculator;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Delivery\Actions\TransitionDeliveryAction;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Models\Communication;
use Closure;
use RuntimeException;

final readonly class NotificationDeliveryTransition
{
    public function __construct(
        private TransitionDeliveryAction $transitions,
        private CommunicationStatusRecalculator $recalculator,
    ) {}

    /** @param (Closure(CommunicationDelivery): void)|null $prepare */
    public function handle(
        string $communicationId,
        string $deliveryId,
        DeliveryStatus $targetStatus,
        ?Closure $prepare = null,
    ): CommunicationDelivery {
        $probe = CommunicationDelivery::query()->findOrFail($deliveryId);

        if (CommunicationDelivery::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(CommunicationDelivery::class, $deliveryId);
        }

        if ($probe->communication_id !== $communicationId) {
            throw new RuntimeException('Delivery does not belong to the supplied communication.');
        }

        if (Communication::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Communication::class, $probe->communication_id);
        }

        return (new CommunicationDelivery)->getConnection()->transaction(function () use ($communicationId, $deliveryId, $targetStatus, $prepare): CommunicationDelivery {
            $communication = Communication::query()
                ->whereKey($communicationId)
                ->lockForUpdate()
                ->firstOrFail();

            $delivery = CommunicationDelivery::query()
                ->where('communication_id', $communication->id)
                ->lockForUpdate()
                ->findOrFail($deliveryId);

            if (! $this->canTransition($communication, $delivery, $targetStatus)) {
                return $delivery;
            }

            if ($prepare !== null) {
                $prepare($delivery);
            }

            $transitioned = $this->transitions->handle($delivery, $targetStatus);
            $this->recalculator->handle($communication->id);

            return $transitioned->fresh() ?? $transitioned;
        });
    }

    private function canTransition(
        Communication $communication,
        CommunicationDelivery $delivery,
        DeliveryStatus $targetStatus,
    ): bool {
        if ($communication->cancelled_at !== null
            || $delivery->cancelled_at !== null
            || in_array($communication->status, [CommunicationStatus::Cancelled, CommunicationStatus::Expired], true)) {
            return false;
        }

        if ($targetStatus === DeliveryStatus::Sending) {
            if ($delivery->status === DeliveryStatus::Failed) {
                return true;
            }

            return in_array($delivery->status, [
                DeliveryStatus::Pending,
                DeliveryStatus::Scheduled,
                DeliveryStatus::Queued,
                DeliveryStatus::Sending,
            ], true) && ! $this->hasTerminalTimestamp($delivery);
        }

        if (in_array($targetStatus, [DeliveryStatus::Sent, DeliveryStatus::Failed], true)) {
            return in_array($delivery->status, [
                DeliveryStatus::Pending,
                DeliveryStatus::Scheduled,
                DeliveryStatus::Queued,
                DeliveryStatus::Sending,
                DeliveryStatus::Accepted,
            ], true);
        }

        return false;
    }

    private function hasTerminalTimestamp(CommunicationDelivery $delivery): bool
    {
        foreach ([
            'accepted_at',
            'sent_at',
            'received_at',
            'delivered_at',
            'opened_at',
            'read_at',
            'clicked_at',
            'replied_at',
            'failed_at',
            'bounced_at',
            'complained_at',
            'expired_at',
            'suppressed_at',
            'unsubscribed_at',
        ] as $timestampColumn) {
            if ($delivery->{$timestampColumn} !== null) {
                return true;
            }
        }

        return false;
    }
}
