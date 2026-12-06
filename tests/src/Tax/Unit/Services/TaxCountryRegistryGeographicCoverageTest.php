<?php

declare(strict_types=1);

use AIArmada\Tax\Data\TaxSystemType;
use AIArmada\Tax\Services\TaxCountryRegistry;

it('reports all seeded Addressing countries without equating incomplete coverage with no VAT', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $coverage = collect($registry->geographicCoverage())->keyBy('code');

    expect($coverage)->toHaveCount(249)
        ->and($coverage['BN']['coverage'])->toBe('no-general-consumption-tax')
        ->and($coverage['AQ']['coverage'])->toBe('manual-configuration')
        ->and($coverage['AQ']['reviewed_on'])->toBe('2026-11-30')
        ->and($coverage['AF']['coverage'])->toBe('manual-configuration')
        ->and($coverage['US']['coverage'])->toBe('state-baseline-preset')
        ->and($registry->forCountry('AQ')->hasPreset())->toBeTrue()
        ->and($registry->forCountry('AQ')->type())->toBe(TaxSystemType::Unspecified)
        ->and($registry->forCountry('BN')->type())->toBe(TaxSystemType::None)
        ->and($registry->forCountry('BN')->validateTaxId('123456'))->toBeFalse();
});

it('requires every bundled tax country to exist in the canonical Addressing catalog', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $canonical = array_column($registry->geographicCoverage(), 'code');

    expect(array_diff($registry->availableCodes(), $canonical))->toBeEmpty()
        ->and(array_diff($canonical, $registry->availableCodes()))->toBeEmpty();
});

it('requires every canonical jurisdiction to have a sourced scope review', function (): void {
    $registry = app(TaxCountryRegistry::class);

    foreach ($registry->geographicCoverage() as $row) {
        expect($row['reviewed_on'])->not->toBeNull()
            ->and($registry->bundledReview($row['code'])['sources'] ?? [])->not->toBeEmpty();
    }
});
