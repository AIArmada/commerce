<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\SaintKittsAndNevis;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class SaintKittsAndNevisAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'KN';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('KN', $address);
    }
}
