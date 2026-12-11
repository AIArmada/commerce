<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use LogicException;

final class DeleteOfferEnrollments
{
    public function execute(string $offerId): void
    {
        $connection = (new AffiliateOfferApplication)->getConnection();

        if ($connection !== (new AffiliateOfferInvitation)->getConnection()
            || $connection !== (new AffiliateOfferDeal)->getConnection()) {
            throw new LogicException('Offer enrollment deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($offerId, $connection): void {
            app(CatalogApi::class)->lockScopedOfferForDeletion($offerId, spl_object_id($connection));

            AffiliateOfferApplication::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();

            AffiliateOfferInvitation::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();

            AffiliateOfferDeal::query()
                ->withoutGlobalScopes()
                ->where('offer_id', $offerId)
                ->delete();
        });
    }
}
