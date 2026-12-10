<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Afghanistan;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class AfghanistanAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'AF';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('AF', $address);
    }
}
