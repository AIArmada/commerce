<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Malawi;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MalawiAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'MW';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('MW', $address);
    }
}
