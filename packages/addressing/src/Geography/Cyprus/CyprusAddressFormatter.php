<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Cyprus;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class CyprusAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'CY';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('CY', $address);
    }
}
