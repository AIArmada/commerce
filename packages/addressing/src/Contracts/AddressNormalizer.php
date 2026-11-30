<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Contracts;

use AIArmada\Addressing\Data\AddressData;

interface AddressNormalizer
{
    /** @param array<array-key, mixed> $data */
    public function normalize(array $data): AddressData;
}
