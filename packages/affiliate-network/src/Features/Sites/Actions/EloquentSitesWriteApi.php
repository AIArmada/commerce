<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Actions;

use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesWriteApi;

final readonly class EloquentSitesWriteApi implements SitesWriteApi
{
    public function __construct(
        private readonly RecordSiteSyncStatus $recordSyncStatus,
        private readonly AdjustMerchantPrepaidBalance $adjustPrepaidBalance,
    ) {}

    public function recordSyncStatus(string $siteId, SiteSyncStatus $status): void
    {
        $this->recordSyncStatus->execute($siteId, $status);
    }

    public function adjustPrepaidBalance(string $siteId, int $deltaMinor): int
    {
        return $this->adjustPrepaidBalance->execute($siteId, $deltaMinor);
    }
}
