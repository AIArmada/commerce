<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Congo;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class CongoAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'CG';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('CG', $address);
    }
}
