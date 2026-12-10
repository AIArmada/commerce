<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Liechtenstein;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class LiechtensteinAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'LI';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('LI', $address);
    }
}
