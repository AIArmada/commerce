<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Database\Query\Builder;

interface AffiliateFactScopeReader
{
    /** @param  list<string>  $affiliateIds */
    public function restrict(Builder $query, string $factTable, array $affiliateIds, bool $matchFactOwner = true): Builder;
}
