<?php

declare(strict_types=1);

use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\EuCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\GenericCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\MalaysiaTaxSystem;
use AIArmada\Tax\Services\TaxCountryRegistry;

it('resolves normalized country codes and a generic fallback', function (): void {
    $registry = app(TaxCountryRegistry::class);

    expect($registry->forCountry(' sg '))->toBeInstanceOf(DataCountryTaxSystem::class)
        ->and($registry->forCountry('SG')->currency())->toBe('SGD')
        ->and($registry->forCountry('MY'))->toBeInstanceOf(MalaysiaTaxSystem::class)
        ->and($registry->forCountry('ZZ'))->toBeInstanceOf(GenericCountryTaxSystem::class)
        ->and($registry->forCountry(null))->toBeInstanceOf(GenericCountryTaxSystem::class)
        ->and($registry->availableCodes())->toContain('CA', 'GB', 'DE', 'US');
});

it('rejects an invalid configured country system', function (): void {
    config(['tax.countries.systems' => [stdClass::class]]);

    new TaxCountryRegistry(new GenericCountryTaxSystem);
})->throws(InvalidArgumentException::class);

it('exposes presets through a single country system contract', function (): void {
    foreach (app(TaxCountryRegistry::class)->all() as $code => $system) {
        expect($system)->toBeInstanceOf(CountryTaxSystemInterface::class)
            ->and($system->countryCode())->toBe($code)
            ->and($system->preset()?->countryCode)->toBe($code);
    }
});

final class SingaporeTaxOverrideForRegistryTest extends DataCountryTaxSystem
{
    public function __construct()
    {
        parent::__construct('SG', [
            'name' => 'Custom Singapore GST',
            'type' => 'gst',
            'currency' => 'SGD',
            'tax_id_label' => 'GST',
            'prices_include_tax' => false,
            'shipping_taxable' => true,
            'rates' => ['standard' => 900],
        ]);
    }
}

it('lets a configured country class override a data definition', function (): void {
    config(['tax.countries.systems' => [SingaporeTaxOverrideForRegistryTest::class]]);

    $registry = new TaxCountryRegistry(new GenericCountryTaxSystem);

    expect($registry->forCountry('SG'))->toBeInstanceOf(SingaporeTaxOverrideForRegistryTest::class)
        ->and($registry->forCountry('SG')->pricesIncludeTax())->toBeFalse()
        ->and($registry->forCountry('GB'))->toBeInstanceOf(DataCountryTaxSystem::class);
});

it('accepts the published Singapore GST registration and UEN formats', function (): void {
    $system = app(TaxCountryRegistry::class)->forCountry('SG');

    foreach (['200312345A', '52912345A', 'T08FC1234A', 'T08LL1234A', 'M91234567X', 'MR2345678A', 'MB2345678A', 'MX2345678A'] as $taxId) {
        expect($system->validateTaxId($taxId))->toBeTrue();
    }

    expect($system->validateTaxId('INVALID'))->toBeFalse()
        ->and($system->validateTaxId('123'))->toBeFalse();
});

it('covers every EU member and uses the Greek VAT prefix EL', function (): void {
    $registry = app(TaxCountryRegistry::class);

    foreach (explode(' ', 'AT BE BG HR CY CZ DK EE FI FR DE GR HU IE IT LV LT LU MT NL PL PT RO SK SI ES SE') as $code) {
        expect($registry->forCountry($code))->toBeInstanceOf(EuCountryTaxSystem::class)
            ->and($registry->forCountry($code)->hasPreset())->toBeTrue();
    }

    expect($registry->forCountry('GR')->validateTaxId('EL123456789'))->toBeTrue()
        ->and($registry->forCountry('ZZ')->hasPreset())->toBeFalse();
});

it('rejects malformed country system configuration before resolving the registry', function (mixed $configured): void {
    config(['tax.countries.systems' => $configured]);

    expect(fn () => TaxCountryRegistry::configuredClasses())
        ->toThrow(InvalidArgumentException::class, 'Configured tax country systems must be an array of class strings.');
})->with([null, MalaysiaTaxSystem::class, 123]);

it('registers the reviewed international VAT presets with their exact standard rates', function (string $code, string $currency, int $rate): void {
    $system = app(TaxCountryRegistry::class)->forCountry($code);
    $preset = $system->preset();

    expect($system->countryCode())->toBe($code)
        ->and($system->currency())->toBe($currency)
        ->and($preset)->not->toBeNull();

    $standard = collect($preset?->rates)->firstWhere('tax_class', 'standard');

    expect($standard['rate'] ?? null)->toBe($rate);
})->with([
    ['KR', 'KRW', 1000],
    ['TW', 'TWD', 500],
    ['KH', 'KHR', 1000],
    ['LA', 'LAK', 1000],
    ['AE', 'AED', 500],
    ['SA', 'SAR', 1500],
    ['BH', 'BHD', 1000],
    ['OM', 'OMR', 500],
    ['CH', 'CHF', 810],
    ['NO', 'NOK', 2500],
    ['ZA', 'ZAR', 1500],
]);

it('includes reviewed national reduced rate bands', function (string $country, string $class, int $rate): void {
    $preset = app(TaxCountryRegistry::class)->forCountry($country)->preset();
    $reduced = collect($preset?->rates)->firstWhere('tax_class', $class);

    expect($reduced['rate'] ?? null)->toBe($rate);
})->with([
    ['FI', 'reduced-13-5', 1350],
    ['VN', 'reduced-5', 500],
    ['EE', 'reduced-13', 1300],
    ['IE', 'reduced-9', 900],
    ['CH', 'reduced', 260],
    ['CH', 'accommodation', 380],
    ['NO', 'food', 1500],
    ['NO', 'reduced', 1200],
]);

it('preserves Swedish food VAT relief as nonoverlapping effective windows', function (): void {
    $preset = app(TaxCountryRegistry::class)->forCountry('SE')->preset();
    $food = collect($preset?->rates)->where('tax_class', 'food')->values();

    expect($food->pluck('rate')->all())->toBe([1200, 600, 1200])
        ->and($food[0]['effective_until'])->toBe('2026-03-31T22:00:00Z')
        ->and($food[1]['effective_from'])->toBe($food[0]['effective_until'])
        ->and($food[1]['effective_until'])->toBe('2027-12-31T23:00:00Z')
        ->and($food[2]['effective_from'])->toBe($food[1]['effective_until']);
});

it('models Latvia essential food relief as a dated rate and restores the ordinary rate', function (): void {
    $preset = app(TaxCountryRegistry::class)->forCountry('LV')->preset();
    $food = collect($preset?->rates)->where('tax_class', 'essential-food')->values();

    expect($food->pluck('rate')->all())->toBe([2100, 1200, 2100])
        ->and($food[0]['effective_until'])->toBe('2026-06-30T21:00:00Z')
        ->and($food[1]['effective_from'])->toBe($food[0]['effective_until'])
        ->and($food[1]['effective_until'])->toBe('2027-06-30T21:00:00Z')
        ->and($food[2]['effective_from'])->toBe($food[1]['effective_until']);
});

it('exposes the Irish livestock VAT band separately from ordinary reduced rates', function (): void {
    $preset = app(TaxCountryRegistry::class)->forCountry('IE')->preset();

    expect(collect($preset?->rates)->firstWhere('tax_class', 'livestock')['rate'])->toBe(480);
});

it('checks documented international tax registration formats', function (string $country, string $valid, string $invalid): void {
    $system = app(TaxCountryRegistry::class)->forCountry($country);

    expect($system->validateTaxId($valid))->toBeTrue()
        ->and($system->validateTaxId($invalid))->toBeFalse();
})->with([
    ['AE', '123456789012345', '1234567890'],
    ['SA', '312345678901233', '112345678901233'],
    ['CH', 'CHE-123.456.789 MWST', 'CHE-123.456.789 VAT'],
    ['CH', 'CHE123456789 TVA', '123456789'],
    ['NO', 'NO123456789MVA', '123456789'],
    ['ZA', '4123456789', '123456789'],
]);

it('publishes a source and coverage review for each bundled country', function (): void {
    $registry = app(TaxCountryRegistry::class);

    foreach ($registry->availableCodes() as $code) {
        $review = $registry->bundledReview($code);
        expect($review)->not->toBeNull()
            ->and($review['reviewed_on'] ?? null)->toMatch('/^\d{4}-\d{2}-\d{2}$/D')
            ->and($review['sources'] ?? [])->not->toBeEmpty();

        foreach ($review['sources'] ?? [] as $source) {
            expect($source)->toStartWith('https://');
        }
    }

    expect($registry->bundledReview(' us ')['coverage'] ?? null)->toBe('zones-only')
        ->and($registry->bundledReview('ZZ'))->toBeNull();
});

it('models Austria permanent basic food rate change without overlapping rates', function (): void {
    $preset = app(TaxCountryRegistry::class)->forCountry('AT')->preset();
    $food = collect($preset?->rates)->where('tax_class', 'basic-food')->values();

    expect($food->pluck('rate')->all())->toBe([1000, 490])
        ->and($food[0]['effective_until'])->toBe('2026-06-30T22:00:00Z')
        ->and($food[1]['effective_from'])->toBe($food[0]['effective_until'])
        ->and($food[1])->not->toHaveKey('effective_until');
});

it('accepts Canadian GST HST business number and account formats only', function (): void {
    $system = app(TaxCountryRegistry::class)->forCountry('CA');

    expect($system->validateTaxId('123456789'))->toBeTrue()
        ->and($system->validateTaxId('123456789 RT 0001'))->toBeTrue()
        ->and($system->validateTaxId('123456789RP0001'))->toBeFalse()
        ->and($system->validateTaxId('invalid'))->toBeFalse();
});

it('includes regional Portuguese rate bands without losing EU country filtering', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $system = $registry->forCountry('PT');

    expect($system)->toBeInstanceOf(EuCountryTaxSystem::class)
        ->and($registry->bundledReview('PT')['coverage'] ?? null)->toBe('regional-preset-with-eu-filter');

    $rates = collect($system->preset()->rates);
    expect($rates->where('zone_code', 'PT-20')->firstWhere('tax_class', 'standard')['rate'])->toBe(1600)
        ->and($rates->where('zone_code', 'PT-30')->firstWhere('tax_class', 'reduced')['rate'])->toBe(400);
});

it('registers the reviewed Latin American baseline rates', function (string $code, string $currency, int $rate): void {
    $system = app(TaxCountryRegistry::class)->forCountry($code);
    $preset = $system->preset();

    expect($system->countryCode())->toBe($code)
        ->and($system->currency())->toBe($currency)
        ->and(collect($preset?->rates)->firstWhere('tax_class', 'standard')['rate'] ?? null)->toBe($rate);
})->with([
    ['MX', 'MXN', 1600],
    ['CL', 'CLP', 1900],
    ['CO', 'COP', 1900],
    ['PE', 'PEN', 1800],
    ['UY', 'UYU', 2200],
    ['AR', 'ARS', 2100],
]);
