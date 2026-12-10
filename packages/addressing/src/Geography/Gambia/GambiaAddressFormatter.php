<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Gambia;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GambiaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GM';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GM', $address);
    }
}
