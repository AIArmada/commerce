<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Catalog\Api;

use Illuminate\Contracts\Database\Query\Expression;

interface OfferNameQuery
{
    public function forColumn(string $offerIdColumn): Expression;
}
