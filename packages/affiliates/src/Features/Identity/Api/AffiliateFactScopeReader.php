<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Database\Query\Builder;

interface AffiliateFactScopeReader
{
    /**
     * Restricts a fact query to rows for the scoped affiliates visible to the current owner.
     */
    public function restrict(Builder $query, AffiliateFactScope $scope): Builder;
}
