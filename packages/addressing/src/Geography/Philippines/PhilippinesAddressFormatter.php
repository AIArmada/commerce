<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Philippines;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class PhilippinesAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'PH';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('PH', $address);
    }
}
