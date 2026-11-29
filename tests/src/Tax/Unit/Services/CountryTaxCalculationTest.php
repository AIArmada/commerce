<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCalculationMemo;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Settings\TaxSettings;

it('uses explicit flags before zone and country defaults', function (): void {
    config(['tax.countries.use_system_defaults' => true]);

    app(InstallCountryTaxAction::class)->execute('SG');
    $calculator = app(TaxCalculator::class);
    $zone = TaxZone::query()->where('code', 'SG')->firstOrFail();

    expect($calculator->calculateTax(10900, 'standard', $zone->id)->taxAmount)->toBe(900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, ['prices_include_tax' => false])->taxAmount)->toBe(900);

    $zone->update(['prices_include_tax' => false, 'shipping_taxable' => false]);

    expect($calculator->calculateTax(10000, 'standard', $zone->id)->includedInPrice)->toBeFalse()
        ->and($calculator->calculateShippingTax(10000, $zone->id)->taxAmount)->toBe(0)
        ->and($calculator->calculateShippingTax(10000, $zone->id, ['shipping_taxable' => true])->taxAmount)->toBe(900);
});

it('resolves Malaysia designated areas and normalized address aliases', function (): void {
    app(InstallCountryTaxAction::class)->execute('MY');
    $calculator = app(TaxCalculator::class);

    foreach (['07000', '87000', '86800'] as $postcode) {
        $context = ['address' => ['country_code' => 'my', 'postal_code' => $postcode]];
        $result = $calculator->calculateTax(10000, context: $context);

        expect($result->taxAmount)->toBe(800)
            ->and($result->zoneName)->toBe('Malaysia Designated Area')
            ->and($calculator->calculateTax(10000, context: $context + ['designated_area_exempt' => true])->taxAmount)->toBe(0);
    }

    expect($calculator->calculateTax(10000, context: ['address' => ['country' => 'MY', 'zip' => '50000']])->taxAmount)->toBe(800);
});

it('selects effective windows without sharing incompatible memo entries', function (): void {
    $zone = TaxZone::query()->create(['name' => 'Scheduled', 'code' => 'SCHEDULED']);
    TaxRate::query()->create([
        'zone_id' => $zone->id,
        'name' => 'Old',
        'rate' => 500,
        'effective_until' => '2027-01-01 00:00:00',
    ]);
    TaxRate::query()->create([
        'zone_id' => $zone->id,
        'name' => 'New',
        'rate' => 700,
        'effective_from' => '2027-01-01 00:00:00',
    ]);

    $calculator = app(TaxCalculator::class);
    $memo = new TaxCalculationMemo;

    expect($calculator->calculateTax(10000, 'standard', $zone->id, [
        'calculated_at' => new DateTimeImmutable('2026-12-31 00:00:00 UTC'),
        '_tax_memo' => $memo,
    ])->taxAmount)->toBe(500)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, [
            'calculated_at' => new DateTimeImmutable('2027-01-01 00:00:00 UTC'),
            '_tax_memo' => $memo,
        ])->taxAmount)->toBe(700);
});

it('requires verified cross border EU business tax registration before reverse charge', function (): void {
    app(InstallCountryTaxAction::class)->execute('DE');
    $calculator = app(TaxCalculator::class);
    $zone = TaxZone::query()->where('code', 'DE')->firstOrFail();
    $context = [
        'seller_country' => 'FR',
        'customer_tax_id' => 'DE123456789',
        'is_b2b' => true,
        'prices_include_tax' => false,
    ];

    expect($calculator->calculateTax(10000, 'standard', $zone->id, $context)->taxAmount)->toBe(1900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, $context + ['customer_tax_id_verified' => true])->taxAmount)->toBe(0)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, array_replace($context, ['seller_country' => 'DE', 'customer_tax_id_verified' => true]))->taxAmount)->toBe(1900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, array_replace($context, ['customer_tax_id' => 'invalid', 'customer_tax_id_verified' => true]))->taxAmount)->toBe(1900);
});

it('calculates Quebec GST and QST without rounding the statutory rate', function (): void {
    app(InstallCountryTaxAction::class)->execute('CA');
    $result = app(TaxCalculator::class)->calculateTax(100000, context: [
        'address' => ['country' => 'CA', 'state' => 'qc'],
        'currency' => 'CAD',
    ]);

    expect($result->taxAmount)->toBe(14975)
        ->and($result->breakdown)->toContain([
            'name' => 'QST',
            'rate' => 997.5,
            'amount' => 9975,
            'is_compound' => false,
        ]);
});

it('expires temporary Vietnam VAT relief at the local legal boundary', function (): void {
    app(InstallCountryTaxAction::class)->execute('VN');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'VN'], 'prices_include_tax' => false];

    expect($calculator->calculateTax(10000, 'reduced', context: $context + [
        'calculated_at' => new DateTimeImmutable('2026-12-31 16:59:59 UTC'),
    ])->taxAmount)->toBe(800)
        ->and($calculator->calculateTax(10000, 'reduced', context: $context + [
            'calculated_at' => new DateTimeImmutable('2026-12-31 17:00:00 UTC'),
        ])->taxAmount)->toBe(1000);
});

it('uses the resolved single-country zone rather than an incompatible address for system defaults', function (): void {
    app(InstallCountryTaxAction::class)->execute('MY');
    $zone = TaxZone::query()->where('code', 'MY')->firstOrFail();

    $result = app(TaxCalculator::class)->calculateTax(10000, 'standard', $zone->id, [
        'address' => ['country' => 'SG'],
    ]);

    expect($result->taxAmount)->toBe(800)
        ->and($result->includedInPrice)->toBeFalse();
});

it('calculates inclusive Singapore and exclusive US sales in the same application', function (): void {
    $installer = app(InstallCountryTaxAction::class);
    $installer->execute('SG');
    $installer->execute('US');

    $zone = TaxZone::query()->where('code', 'US-CA')->firstOrFail();
    TaxRate::query()->create([
        'zone_id' => $zone->id,
        'name' => 'Merchant sales tax',
        'rate' => 725,
        'is_shipping' => false,
    ]);

    $calculator = app(TaxCalculator::class);
    $singapore = $calculator->calculateTax(10900, context: [
        'address' => new AddressData(country: 'Singapore', countryCode: 'sg'),
        'currency' => 'SGD',
    ]);
    $us = $calculator->calculateTax(10000, context: [
        'address' => ['countryCode' => 'us', 'region' => 'ca', 'zip' => '90210'],
        'currency' => 'USD',
    ]);

    expect($singapore->taxAmount)->toBe(900)
        ->and($singapore->includedInPrice)->toBeTrue()
        ->and($singapore->currency)->toBe('SGD')
        ->and($us->taxAmount)->toBe(725)
        ->and($us->includedInPrice)->toBeFalse()
        ->and($us->currency)->toBe('USD');
});

it('falls back to application settings when country defaults are disabled', function (): void {
    app(InstallCountryTaxAction::class)->execute('SG');
    config(['tax.countries.use_system_defaults' => false]);
    app()->bind(TaxSettings::class, fn () => throw new RuntimeException('Use configured defaults.'));
    config(['tax.defaults.prices_include_tax' => false]);

    $result = app(TaxCalculator::class)->calculateTax(10000, context: [
        'address' => ['country' => 'SG'],
    ]);

    expect($result->taxAmount)->toBe(900)
        ->and($result->includedInPrice)->toBeFalse();
});

it('uses the scheduled Thailand VAT rate until the statutory reduction expires', function (): void {
    app(InstallCountryTaxAction::class)->execute('TH');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'TH'], 'prices_include_tax' => false];

    expect($calculator->calculateTax(10000, context: $context + [
        'calculated_at' => new DateTimeImmutable('2027-09-30 16:59:59 UTC'),
    ])->taxAmount)->toBe(700)
        ->and($calculator->calculateTax(10000, context: $context + [
            'calculated_at' => new DateTimeImmutable('2027-09-30 17:00:00 UTC'),
        ])->taxAmount)->toBe(1000);
});

it('distinguishes Malaysian service tax and sales tax classes', function (): void {
    app(InstallCountryTaxAction::class)->execute('MY');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'MY', 'postcode' => '50000']];

    expect($calculator->calculateTax(10000, 'standard', context: $context)->taxAmount)->toBe(800)
        ->and($calculator->calculateTax(10000, 'reduced', context: $context)->taxAmount)->toBe(600)
        ->and($calculator->calculateTax(10000, 'sales-5', context: $context)->taxAmount)->toBe(500)
        ->and($calculator->calculateTax(10000, 'sales-10', context: $context)->taxAmount)->toBe(1000);
});
