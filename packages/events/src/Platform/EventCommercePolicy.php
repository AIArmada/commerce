<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Ticketing\Data\PricingMode;
use InvalidArgumentException;

final class EventCommercePolicy
{
    public static function defaultPricingMode(): PricingMode
    {
        $value = config('events.features.commerce.default_pricing_mode', PricingMode::Free->value);

        if (! is_string($value)) {
            throw new InvalidArgumentException('Default event pricing mode must be a valid pricing mode.');
        }

        return PricingMode::from($value);
    }

    public static function acceptsPricingMode(PricingMode $mode, bool $paidModesEnabled): bool
    {
        return $mode === PricingMode::Free || $paidModesEnabled;
    }

    public static function assertRegistrationMode(RegistrationMode $registration, PricingMode $pricing): void
    {
        if ($registration === RegistrationMode::None && $pricing !== PricingMode::Free) {
            throw new InvalidArgumentException('Paid and mixed events must use registration or ticketing.');
        }
    }
}
