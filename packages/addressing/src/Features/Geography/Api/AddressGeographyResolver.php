<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Api;

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Data\ResolvedAddressGeographyData;

interface AddressGeographyResolver
{
    /**
     * Resolve canonical geographic identities for an address.
     *
     * @param  array<string, string|null>  $assignments  Validated address area roles
     */
    public function resolve(AddressData $address, array $assignments = []): ResolvedAddressGeographyData;
}
