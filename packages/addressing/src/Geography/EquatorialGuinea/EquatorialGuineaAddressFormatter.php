<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\EquatorialGuinea;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class EquatorialGuineaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GQ';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GQ', $address);
    }
}
