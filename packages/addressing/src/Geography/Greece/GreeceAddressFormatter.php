<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Greece;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GreeceAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GR';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GR', $address);
    }
}
