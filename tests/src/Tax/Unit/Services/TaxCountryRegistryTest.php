<?php

declare(strict_types=1);

use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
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
