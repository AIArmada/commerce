<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Queries;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferNameQuery;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use Illuminate\Contracts\Database\Query\Expression;
use InvalidArgumentException;

final class EloquentOfferNameQuery implements OfferNameQuery
{
    public function forColumn(string $offerIdColumn): Expression
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', $offerIdColumn) !== 1) {
            throw new InvalidArgumentException('Offer column must be a qualified column identifier.');
        }

        return new IdentifierExpression(
            'select %s from %s where %s = %s',
            ['affiliate_network_offers.name', 'affiliate_network_offers', 'affiliate_network_offers.id', $offerIdColumn],
            [1],
        );
    }
}
