<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Database\Query\Builder;

interface AffiliateFactScopeReader
{
    public function restrict(Builder $query, AffiliateFactScope $scope): Builder;
}
