<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Japan;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class JapanAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'JP';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('JP', $address);
    }
}
