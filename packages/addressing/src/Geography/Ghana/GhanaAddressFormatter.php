<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Ghana;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GhanaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GH';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GH', $address);
    }
}
