<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Settings;

use Spatie\LaravelSettings\Settings;

class PromotionalPricingSettings extends Settings
{
    public bool $flashSalesEnabled;

    public int $defaultFlashSaleDurationHours;

    public int $maxDiscountPercentage;

    public bool $allowPromotionStacking;

    public int $maxStackablePromotions;

    public bool $showOriginalPrice;

    public bool $showCountdownTimers;

    public static function group(): string
    {
        return 'pricing_promotional';
    }
}
