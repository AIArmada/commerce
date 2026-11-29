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
