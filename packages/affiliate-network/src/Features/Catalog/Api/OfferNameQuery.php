<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Illuminate\Database\Query\Builder;

final class OfferNameQuery
{
    public static function forColumn(string $offerIdColumn): Builder
    {
        $offer = new AffiliateOffer;

        return $offer->newQuery()
            ->withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->select($offer->qualifyColumn('name'))
            ->whereColumn($offer->getQualifiedKeyName(), $offerIdColumn)
            ->toBase();
    }
}
