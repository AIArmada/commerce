<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Oman;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class OmanAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'OM';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('OM', $address);
    }
}
