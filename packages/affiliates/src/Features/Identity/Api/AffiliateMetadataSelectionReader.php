<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Illuminate\Database\Query\Builder;

interface AffiliateMetadataSelectionReader
{
    /** @param  list<array<string, mixed>>  $selections */
    public function globalMatchingIdsQuery(array $selections, int $connectionIdentity, ?string $factTable = null): Builder;
}
