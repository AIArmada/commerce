<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\NewCaledonia;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class NewCaledoniaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'NC';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('NC', $address);
    }
}
