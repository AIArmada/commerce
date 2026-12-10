<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Api;

use Closure;

interface AffiliateMetadataSelectionReader
{
    /**
     * Returns a scope restricting a fact query to affiliates matching the metadata
     * selection, correlated to the fact row owner tuple when a fact table is given.
     *
     * @param  list<array<string, mixed>>  $selections
     */
    public function globalSelectionScope(array $selections, ?string $factTable = null): Closure;
}
