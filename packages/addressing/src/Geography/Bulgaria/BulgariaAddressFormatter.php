<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Bulgaria;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class BulgariaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'BG';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('BG', $address);
    }
}
