<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\France;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class FranceAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'FR';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('FR', $address);
    }
}
