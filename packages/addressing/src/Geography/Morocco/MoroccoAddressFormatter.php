<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Morocco;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MoroccoAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'MA';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('MA', $address);
    }
}
