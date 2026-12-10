<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Returns\Queries;

use AIArmada\Shipping\Features\Returns\Api\PackageReturnItemData;
use AIArmada\Shipping\Features\Returns\Api\ReturnsApi;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\States\ReturnAuthorizationStatus;
use AIArmada\Shipping\Features\Returns\States\RmaApproved;
use AIArmada\Shipping\Features\Returns\States\RmaDraft;
use AIArmada\Shipping\Features\Returns\States\RmaPending;

final readonly class EloquentReturnsApi implements ReturnsApi
{
    public function returnAuthorizationModelClass(): string
    {
        return ReturnAuthorization::class;
    }

    public function statusOptions(): array
    {
        return ReturnAuthorizationStatus::options();
    }

    public function pendingStatusValue(): string
    {
        return RmaPending::getMorphClass();
    }

    public function draftStatusValue(): string
    {
        return RmaDraft::getMorphClass();
    }

    public function approvedStatusValue(): string
    {
        return RmaApproved::getMorphClass();
    }

    public function statusLabel(string $statusValue): string
    {
        return $this->stateFor($statusValue)?->label() ?? $statusValue;
    }

    public function statusColor(string $statusValue): string
    {
        return $this->stateFor($statusValue)?->color() ?? 'gray';
    }

    public function isPendingStatus(string $statusValue): bool
    {
        return $this->stateFor($statusValue)?->isPending() ?? false;
    }

    public function isApprovedStatus(string $statusValue): bool
    {
        return $this->stateFor($statusValue)?->isApproved() ?? false;
    }

    public function isReceivedStatus(string $statusValue): bool
    {
        $authorization = new ReturnAuthorization;
        $authorization->setAttribute('status', $statusValue);

        return $authorization->isReceived();
    }

    public function isDraftStatus(string $statusValue): bool
    {
        return $statusValue === $this->draftStatusValue();
    }

    public function isPackageReturn(array $attributes): bool
    {
        return ($attributes['order_item_id'] ?? null) !== null
            || ($attributes['package_unit_ordinal'] ?? null) !== null;
    }

    public function packageReturnItems(string $authorizationId): array
    {
        return array_values(ReturnAuthorization::query()
            ->findOrFail($authorizationId)
            ->items()
            ->get()
            ->map(fn ($item): PackageReturnItemData => new PackageReturnItemData(
                id: (string) $item->getKey(),
                name: (string) $item->getAttribute('name'),
                quantityApproved: (int) $item->getAttribute('quantity_approved'),
            ))
            ->all());
    }

    private function stateFor(string $statusValue): ?ReturnAuthorizationStatus
    {
        if ($statusValue === '') {
            return null;
        }

        $authorization = new ReturnAuthorization;
        $authorization->setAttribute('status', $statusValue);
        $state = $authorization->status;

        return $state->getValue() === $statusValue ? $state : null;
    }
}
