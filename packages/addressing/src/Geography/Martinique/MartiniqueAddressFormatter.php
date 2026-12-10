<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Martinique;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MartiniqueAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'MQ';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('MQ', $address);
    }
}
