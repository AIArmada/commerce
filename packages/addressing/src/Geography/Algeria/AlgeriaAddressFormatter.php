<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Algeria;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class AlgeriaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'DZ';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('DZ', $address);
    }
}
