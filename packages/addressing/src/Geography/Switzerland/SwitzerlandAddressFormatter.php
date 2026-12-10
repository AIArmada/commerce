<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Switzerland;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class SwitzerlandAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'CH';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('CH', $address);
    }
}
