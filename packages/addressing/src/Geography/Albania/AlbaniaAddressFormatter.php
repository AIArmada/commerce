<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Albania;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class AlbaniaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'AL';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('AL', $address);
    }
}
