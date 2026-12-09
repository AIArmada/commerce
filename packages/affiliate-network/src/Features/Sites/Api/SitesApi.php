<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Api;

use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;

interface SitesApi
{
    public function findById(string $siteId): ?SiteRecord;

    public function findByIdUnscoped(string $siteId): ?SiteRecord;

    public function lockSiteUnscoped(string $siteId, int $connectionId): ?SiteRecord;

    public function findByIdOrDomainUnscoped(string $identifier): ?SiteRecord;

    public function isVerified(string $siteId): bool;

    public function matchesCatalogToken(string $siteId, ?string $token): bool;

    public function recordSyncStatus(string $siteId, SiteSyncStatus $status): void;

    public function adjustPrepaidBalance(string $siteId, int $deltaMinor): int;

    public function countVerifiedSitesUnscoped(): int;

    public function siteModelClass(): string;

    public function countSites(): int;

    public function countVerifiedSites(): int;

    /** @param array<string, mixed> $data */
    public function createSite(array $data): SiteRecord;

    /** @param array<string, mixed> $data */
    public function updateSite(string $siteId, array $data): SiteRecord;

    public function verifySite(string $siteId, ?string $method = null): SiteRecord;

    public function verifySiteByStrategy(string $siteId, string $method): SiteRecord;

    public function rejectSite(string $siteId): SiteRecord;

    public function suspendSite(string $siteId): SiteRecord;

    public function reinstateSite(string $siteId): SiteRecord;

    public function rotateCatalogToken(string $siteId): string;
}
