<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Sites\Queries;

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Data\SiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\AdjustMerchantPrepaidBalance;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\CreateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RecordSiteSyncStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\ReinstateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RejectSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\RotateCatalogToken;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\SuspendSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\UpdateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\VerifySite;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\VerifySiteByStrategy;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use LogicException;

final class EloquentSitesApi implements SitesApi
{
    public function __construct(
        private readonly SiteLookupQuery $lookup,
        private readonly RecordSiteSyncStatus $recordSyncStatus,
        private readonly AdjustMerchantPrepaidBalance $adjustPrepaidBalance,
        private readonly CreateSite $createSite,
        private readonly UpdateSite $updateSite,
        private readonly VerifySite $verifySite,
        private readonly VerifySiteByStrategy $verifySiteByStrategy,
        private readonly RejectSite $rejectSite,
        private readonly SuspendSite $suspendSite,
        private readonly ReinstateSite $reinstateSite,
        private readonly RotateCatalogToken $rotateCatalogToken,
    ) {}

    public function findById(string $siteId): ?SiteRecord
    {
        return $this->lookup->findById($siteId)?->toRecord();
    }

    public function findByIdUnscoped(string $siteId): ?SiteRecord
    {
        return $this->lookup->findByIdUnscoped($siteId)?->toRecord();
    }

    public function lockSiteUnscoped(string $siteId, int $connectionId): ?SiteRecord
    {
        $query = $this->lookup->siteModel()::query()->withoutGlobalScopes();
        $connection = $query->getConnection();

        if (spl_object_id($connection) !== $connectionId || $connection->transactionLevel() === 0) {
            throw new LogicException('Site locking requires the conversion transaction connection.');
        }

        return $query->whereKey($siteId)->lockForUpdate()->first()?->toRecord();
    }

    public function findByIdOrDomainUnscoped(string $identifier): ?SiteRecord
    {
        return $this->lookup->findByIdOrDomainUnscoped($identifier)?->toRecord();
    }

    public function isVerified(string $siteId): bool
    {
        return $this->lookup->findByIdUnscoped($siteId)?->isVerified() ?? false;
    }

    public function matchesCatalogToken(string $siteId, ?string $token): bool
    {
        return $this->lookup->findByIdUnscoped($siteId)?->matchesCatalogToken($token) ?? false;
    }

    public function recordSyncStatus(string $siteId, SiteSyncStatus $status): void
    {
        $this->recordSyncStatus->execute($siteId, $status);
    }

    public function adjustPrepaidBalance(string $siteId, int $deltaMinor): int
    {
        return $this->adjustPrepaidBalance->execute($siteId, $deltaMinor);
    }

    public function countVerifiedSitesUnscoped(): int
    {
        return $this->lookup->siteModel()::query()->withoutOwnerScope()->where('status', SiteStatus::Verified)->count();
    }

    public function siteModelClass(): string
    {
        return AffiliateSite::class;
    }

    public function countSites(): int
    {
        return AffiliateSite::query()->count();
    }

    public function countVerifiedSites(): int
    {
        return AffiliateSite::query()->where('status', SiteStatus::Verified)->count();
    }

    public function createSite(array $data): SiteRecord
    {
        return $this->createSite->execute($data)->toRecord();
    }

    public function updateSite(string $siteId, array $data): SiteRecord
    {
        return $this->updateSite->execute($this->site($siteId), $data)->toRecord();
    }

    public function verifySite(string $siteId, ?string $method = null): SiteRecord
    {
        return $this->verifySite->execute($this->site($siteId), $method)->toRecord();
    }

    public function verifySiteByStrategy(string $siteId, string $method): SiteRecord
    {
        return $this->verifySiteByStrategy->execute($this->site($siteId), $method)->toRecord();
    }

    public function rejectSite(string $siteId): SiteRecord
    {
        return $this->rejectSite->execute($this->site($siteId))->toRecord();
    }

    public function suspendSite(string $siteId): SiteRecord
    {
        return $this->suspendSite->execute($this->site($siteId))->toRecord();
    }

    public function reinstateSite(string $siteId): SiteRecord
    {
        return $this->reinstateSite->execute($this->site($siteId))->toRecord();
    }

    public function rotateCatalogToken(string $siteId): string
    {
        return $this->rotateCatalogToken->execute($this->site($siteId));
    }

    private function site(string $siteId): AffiliateSite
    {
        return AffiliateSite::query()->findOrFail($siteId);
    }
}
