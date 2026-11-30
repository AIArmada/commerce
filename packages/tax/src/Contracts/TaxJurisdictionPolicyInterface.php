<?php

declare(strict_types=1);

namespace AIArmada\Tax\Contracts;

use AIArmada\Tax\Data\TaxJurisdictionData;

interface TaxJurisdictionPolicyInterface
{
    /**
     * Select the jurisdictions in which collection is legally required for this supply.
     *
     * @param  list<TaxJurisdictionData>  $candidates  Address-matched, owner-scoped zones
     * @param  array<string, mixed>  $context  Trusted server-side context; never raw checkout input
     * @return list<string> Selected zone IDs, all of which must belong to the candidates
     */
    public function select(array $candidates, string $taxClass, array $context): array;
}
