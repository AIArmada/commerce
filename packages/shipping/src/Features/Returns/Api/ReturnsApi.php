<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Returns\Api;

interface ReturnsApi
{
    public function returnAuthorizationModelClass(): string;

    /** @return array<string, string> */
    public function statusOptions(): array;

    public function pendingStatusValue(): string;

    public function draftStatusValue(): string;

    public function approvedStatusValue(): string;

    public function statusLabel(string $statusValue): string;

    public function statusColor(string $statusValue): string;

    public function isPendingStatus(string $statusValue): bool;

    public function isApprovedStatus(string $statusValue): bool;

    public function isReceivedStatus(string $statusValue): bool;

    public function isDraftStatus(string $statusValue): bool;

    /** @param array<string, mixed> $attributes */
    public function isPackageReturn(array $attributes): bool;

    /** @return list<PackageReturnItemData> */
    public function packageReturnItems(string $authorizationId): array;
}
