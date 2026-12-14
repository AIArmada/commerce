<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ReserveConversionFunding
{
    public function __construct(
        private CatalogApi $catalog,
        private SitesApi $sites,
        private CheckOfferCaps $caps,
    ) {}

    public function execute(string $offerId, string $affiliateId, string $siteId, int $commissionMinor, int $payoutMinor, CarbonImmutable $occurredAt, int $connectionIdentity): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Commercial funding requires a verified merchant site and matching offer.');
        }

        $this->caps->check($offerId, $affiliateId, $payoutMinor, $occurredAt, $commissionMinor);

        if ($site->prepaidBalanceMinor === null || $commissionMinor === 0) {
            return;
        }

        if ($site->prepaidBalanceMinor < $commissionMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $this->sites->adjustPrepaidBalance($siteId, -$commissionMinor);
    }
}
