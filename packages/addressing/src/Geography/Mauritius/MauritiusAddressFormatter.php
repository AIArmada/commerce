<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\Mauritius;

use AIArmada\Addressing\Contracts\CountryAddressFormatter;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Support\AddressFormatRenderer;

final class MauritiusAddressFormatter implements CountryAddressFormatter
{
    public static function countryCode(): string
    {
        return 'MU';
    }

    public function format(AddressData $address): string
    {
        return AddressFormatRenderer::format('MU', $address);
    }
}
