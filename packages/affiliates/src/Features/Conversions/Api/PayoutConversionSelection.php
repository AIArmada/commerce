<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface PayoutConversionSelection
{
    /** @param list<string> $conversionIds */
    public function manual(array $conversionIds, int $connectionIdentity, bool $lockForUpdate = true): PayoutSelectionRecord;

    /**
     * @param  list<string>|null  $selectedIds
     * @return array<string, string>
     */
    public function manualOptions(string $affiliateId, ?string $search = null, ?array $selectedIds = null): array;

    /** @param list<string> $conversionIds */
    public function assertManualSelection(array $conversionIds, string $affiliateId): void;

    public function scheduled(string $affiliateId, int $availableMinor, string $currency, bool $lockForUpdate, int $connectionIdentity): PayoutAllocation;
}
