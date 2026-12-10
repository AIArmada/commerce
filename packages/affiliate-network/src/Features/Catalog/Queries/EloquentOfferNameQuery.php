<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferNameQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use Illuminate\Database\Query\Builder;

final class EloquentOfferNameQuery implements OfferNameQuery
{
    public function forColumn(string $offerIdColumn): Builder
    {
        return (new AffiliateOffer)->getConnection()->table('affiliate_network_offers')
            ->select('affiliate_network_offers.name')
            ->whereColumn('affiliate_network_offers.id', $offerIdColumn);
    }
}
