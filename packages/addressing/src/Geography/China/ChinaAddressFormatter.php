<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\China;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class ChinaAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'CN';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('CN', $address);
    }
}
