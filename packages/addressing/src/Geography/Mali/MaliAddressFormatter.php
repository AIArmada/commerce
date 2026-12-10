<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Mali;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MaliAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'ML';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('ML', $address);
    }
}
