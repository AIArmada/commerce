<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Georgia;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class GeorgiaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'GE';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('GE', $address);
    }
}
