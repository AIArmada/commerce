<?php

declare(strict_types=1);

namespace AIArmada\Tax\Settings;

use Spatie\LaravelSettings\Settings;

class TaxSettings extends Settings
{
    public bool $enabled;

    public float $defaultTaxRate;

    public string $defaultTaxName;

    public bool $pricesIncludeTax;

    public bool $taxBasedOnShippingAddress;

    public bool $digitalGoodsTaxable;

    public bool $shippingTaxable;

    public string $taxIdLabel;

    public bool $validateTaxIds;

    public bool $requireExemptionCertificate;

    public static function group(): string
    {
        return 'tax';
    }
}
