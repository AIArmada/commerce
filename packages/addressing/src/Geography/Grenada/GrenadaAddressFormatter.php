<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Grenada;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GrenadaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GD';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GD', $address);
    }
}
