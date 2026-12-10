<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Ecuador;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class EcuadorAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'EC';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('EC', $address);
    }
}
