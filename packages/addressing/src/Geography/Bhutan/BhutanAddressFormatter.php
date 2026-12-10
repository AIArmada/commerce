<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Bhutan;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class BhutanAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'BT';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('BT', $address);
    }
}
