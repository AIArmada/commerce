<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Somalia;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class SomaliaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'SO';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('SO', $address);
    }
}
