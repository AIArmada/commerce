<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Snapshots\Api;

use AIArmada\Cart\Data\AbandonedCartRecoveryData;
use AIArmada\Cart\Data\CartSnapshotData;
use AIArmada\Cart\Data\CartStatsData;
use AIArmada\Cart\Data\SnapshotExportData;
use Carbon\CarbonImmutable;

interface SnapshotsApi
{
    public function snapshotModelClass(): string;

    public function snapshotItemModelClass(): string;

    public function snapshotTable(): string;

    public function ownerScopingEnabled(): bool;

    public function includeGlobalRecords(): bool;

    public function clearLiveCart(string $snapshotId): void;

    public function destroyLiveCart(string $snapshotId): void;

    public function cartSummary(string $snapshotId): CartSnapshotData;

    public function abandonedCartCountSince(CarbonImmutable $since): int;

    public function cartStats(): CartStatsData;

    /** @return array<string, string> */
    public function distinctCartInstances(): array;

    /** @return array<string, string> */
    public function distinctCartCurrencies(): array;

    public function exportSnapshot(string $snapshotId): SnapshotExportData;

    public function abandonedCartRecoveryData(string $snapshotId, ?string $ownerType, string | int | null $ownerId): ?AbandonedCartRecoveryData;

    public function liveCartId(string $instance, string $identifier, ?string $ownerType, string | int | null $ownerId): ?string;
}
