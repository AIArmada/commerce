<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Turkiye;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class TurkiyeAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'TR';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('TR', $address);
    }
}
