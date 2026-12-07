<?php

declare(strict_types=1);

use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Platform\EventCommercePolicy;
use AIArmada\Ticketing\Data\PricingMode;

it('permits free walk-in and rejects paid or mixed walk-in configuration', function (): void {
    EventCommercePolicy::assertRegistrationMode(RegistrationMode::None, PricingMode::Free);

    expect(fn () => EventCommercePolicy::assertRegistrationMode(RegistrationMode::None, PricingMode::Paid))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => EventCommercePolicy::assertRegistrationMode(RegistrationMode::None, PricingMode::Mixed))
        ->toThrow(InvalidArgumentException::class);
});

it('distinguishes capability gating from the configured pricing mode', function (): void {
    config()->set('events.features.commerce.default_pricing_mode', 'mixed');

    expect(EventCommercePolicy::defaultPricingMode())->toBe(PricingMode::Mixed)
        ->and(EventCommercePolicy::acceptsPricingMode(PricingMode::Free, false))->toBeTrue()
        ->and(EventCommercePolicy::acceptsPricingMode(PricingMode::Paid, false))->toBeFalse()
        ->and(EventCommercePolicy::acceptsPricingMode(PricingMode::Mixed, true))->toBeTrue();

    config()->set('events.features.commerce.default_pricing_mode', 'invalid');

    expect(fn () => EventCommercePolicy::defaultPricingMode())->toThrow(ValueError::class);
});
