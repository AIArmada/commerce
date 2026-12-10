<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Maldives;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MaldivesAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'MV';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('MV', $address);
    }
}
