<?php

declare(strict_types=1);

namespace AIArmada\Tax\Settings;

use Spatie\LaravelSettings\Settings;

class TaxZoneSettings extends Settings
{
    public bool $multiZoneEnabled;

    public ?string $defaultZoneId;

    public bool $autoDetectZone;

    public string $fallbackBehavior;

    public bool $compoundTaxEnabled;

    public bool $showTaxBreakdown;

    public static function group(): string
    {
        return 'tax_zones';
    }
}
