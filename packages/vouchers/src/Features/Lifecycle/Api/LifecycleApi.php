<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Api;

use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherUsageData;
use Carbon\CarbonImmutable;

interface LifecycleApi
{
    public function voucherModelClass(): string;

    public function voucherUsageModelClass(): string;

    /** @return array<string, string> */
    public function voucherStatusOptions(): array;

    public function activeVoucherStatus(): string;

    public function expiredVoucherStatus(): string;

    public function depletedVoucherStatus(): string;

    public function voucherStatusLabel(string $status): string;

    public function voucherStatusKey(string $status): string;

    public function canActivateVoucher(string $voucherId): bool;

    public function canPauseVoucher(string $voucherId): bool;

    public function voucherVisibleToCurrentOwner(string $voucherId): bool;

    public function manualRedemptionVoucher(string $voucherId): ?VoucherData;

    /** @return array<string, mixed> */
    public function voucherStatistics(string $voucherId): array;

    /** @return array{total: int, active: int, upcoming: int, expired: int, manual_redemptions: int, total_discount_minor: int} */
    public function overviewStatistics(): array;

    /** @return list<string> */
    public function visibleVoucherIds(): array;

    public function usageCount(string $voucherId): int;

    /** @return array<string, int> */
    public function dailyRedemptionCounts(CarbonImmutable $start, CarbonImmutable $end): array;

    /** @return array{total_redemptions: int, total_savings_minor: int, currency: string, unique_customers: int} */
    public function usageSummary(string $voucherId): array;

    /** @return list<VoucherUsageData> */
    public function usageTimeline(string $voucherId, int $limit): array;

    public function usageData(string $usageId): ?VoucherUsageData;

    /** @return list<VoucherData> */
    public function suggestionCandidates(string $currency, int $limit = 50): array;

    public function resolveSuggestionVoucher(string $voucherId): ?VoucherData;

    public function remainingUses(string $voucherId): ?int;
}
