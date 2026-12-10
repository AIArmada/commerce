<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Database\Eloquent\Builder;

interface AffiliateMetadataSelectionReader
{
    /** @param  list<array<string, mixed>>  $selections */
    public function restrictToGlobalSelection(Builder $factQuery, string $affiliateIdColumn, array $selections, bool $matchFactOwner = true): Builder;
}
