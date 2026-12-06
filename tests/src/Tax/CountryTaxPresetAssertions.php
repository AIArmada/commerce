<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Tax;

use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Services\TaxCalculator;

final class CountryTaxPresetAssertions
{
    public static function verify(string $code, string $currency, int $rate): void
    {
        app(InstallCountryTaxAction::class)->execute($code);

        $result = app(TaxCalculator::class)->calculateTax(10000, context: [
            'address' => ['country' => $code],
            'currency' => $currency,
            'prices_include_tax' => false,
        ]);

        expect($result->taxAmount)->toBe($rate)
            ->and($result->currency)->toBe($currency)
            ->and($result->zoneId)->not->toBeNull();
    }
}
