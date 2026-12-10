<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\HongKong;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class HongKongAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'HK';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('HK', $address);
    }
}
