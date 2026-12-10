<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Zimbabwe;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class ZimbabweAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'ZW';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('ZW', $address);
    }
}
