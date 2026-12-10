<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Gabon;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GabonAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GA';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GA', $address);
    }
}
