<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Events;

use AIArmada\Jnt\Contracts\StatusMappingStrategyInterface;
use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Data\TrackingDetailData;
use AIArmada\Jnt\Data\TrackingStatus;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class TrackingUpdatedEvent
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(public readonly TrackingData $tracking) {}

    public function getOrderId(): ?string
    {
        return $this->tracking->orderId;
    }

    public function getTrackingNumber(): string
    {
        return $this->tracking->trackingNumber;
    }

    public function getLatestStatus(): ?string
    {
        return $this->tracking->getLatestDetail()?->scanType;
    }

    public function getLatestDescription(): ?string
    {
        return $this->tracking->getLatestDetail()?->description;
    }

    public function getLatestLocation(): ?string
    {
        $latest = $this->tracking->getLatestDetail();

        if ($latest === null) {
            return null;
        }

        $parts = array_filter([
            $latest->scanNetworkCity ?? null,
            $latest->scanNetworkProvince ?? null,
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    public function isDelivered(): bool
    {
        return collect($this->tracking->details)->some(
            fn (TrackingDetailData $detail): bool => $detail->isDelivered()
        );
    }

    public function isInTransit(): bool
    {
        return collect($this->tracking->details)->some(
            fn (TrackingDetailData $detail): bool => $detail->isInTransit()
        );
    }

    public function hasProblems(): bool
    {
        return collect($this->tracking->details)->some(
            fn (TrackingDetailData $detail): bool => in_array($this->resolveStatus($detail), [
                TrackingStatus::Exception,
                TrackingStatus::DeliveryAttempted,
                TrackingStatus::ReturnInitiated,
                TrackingStatus::Returned,
            ], true)
        );
    }

    public function isCollected(): bool
    {
        return collect($this->tracking->details)->some(
            fn (TrackingDetailData $detail): bool => $this->resolveStatus($detail) === TrackingStatus::PickedUp
        );
    }

    private function resolveStatus(TrackingDetailData $detail): TrackingStatus
    {
        $description = $detail->description !== ''
            ? $detail->description
            : ($detail->scanTypeName !== '' ? $detail->scanTypeName : $detail->scanType);

        return app(StatusMappingStrategyInterface::class)->resolve(
            scanTypeCode: $detail->scanTypeCode !== '' ? $detail->scanTypeCode : null,
            statusDescription: $description !== '' ? $description : null,
        );
    }

    /**
     * @return array<int, TrackingDetailData>
     */
    public function getDetails(): array
    {
        return $this->tracking->details;
    }

    public function getDetailCount(): int
    {
        return count($this->tracking->details);
    }
}
