<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Api;

use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;

interface SitesWriteApi
{
    public function recordSyncStatus(string $siteId, SiteSyncStatus $status): void;

    public function adjustPrepaidBalance(string $siteId, int $deltaMinor): int;
}
