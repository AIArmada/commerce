<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Exceptions\TaxZoneNotFoundException;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCalculationMemo;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Settings\TaxSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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

it('resolves Malaysian designated areas from canonical state identity, not postcode guesses', function (): void {
    app(InstallCountryTaxAction::class)->execute('MY');
    $calculator = app(TaxCalculator::class);

    $context = ['address' => ['country_code' => 'MY', 'state' => '15', 'postal_code' => '87000']];
    expect($calculator->calculateTax(10000, context: $context)->zoneName)->toBe('Malaysia Designated Area')
        ->and($calculator->calculateTax(10000, context: $context + ['designated_area_exempt' => true])->taxAmount)->toBe(0)
        ->and($calculator->calculateTax(10000, context: ['address' => ['country' => 'MY', 'postcode' => '87000'], 'designated_area_exempt' => true])->taxAmount)->toBe(800);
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
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, $context + ['customer_tax_id_verified' => true])->taxAmount)->toBe(1900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, $context + ['eu_cross_border_relief_eligible' => true])->taxAmount)->toBe(1900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, $context + ['customer_tax_id_verified' => true, 'eu_cross_border_relief_eligible' => true])->taxAmount)->toBe(0)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, array_replace($context, ['seller_country' => 'DE', 'customer_tax_id_verified' => true, 'eu_cross_border_relief_eligible' => true]))->taxAmount)->toBe(1900)
        ->and($calculator->calculateTax(10000, 'standard', $zone->id, array_replace($context, ['customer_tax_id' => 'invalid', 'customer_tax_id_verified' => true, 'eu_cross_border_relief_eligible' => true]))->taxAmount)->toBe(1900);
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
        'address' => ['countryCode' => 'us', 'state' => 'ca', 'zip' => 90210],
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

it('stores and resolves effective rate boundaries in UTC under a non-UTC app timezone', function (): void {
    $timezone = date_default_timezone_get();
    $configured = config('app.timezone');
    config(['app.timezone' => 'Asia/Kuala_Lumpur']);
    date_default_timezone_set('Asia/Kuala_Lumpur');

    try {
        $installer = app(InstallCountryTaxAction::class);
        $installer->execute('VN');
        $installer->execute('TH');
        $calculator = app(TaxCalculator::class);

        foreach ([['VN', 'reduced', '2026-12-31', 800], ['TH', 'standard', '2027-09-30', 700]] as [$country, $class, $date, $rate]) {
            $context = ['address' => ['country' => $country], 'prices_include_tax' => false];
            expect($calculator->calculateTax(10000, $class, context: $context + [
                'calculated_at' => new DateTimeImmutable($date . 'T16:59:59Z'),
            ])->taxAmount)->toBe($rate)
                ->and($calculator->calculateTax(10000, $class, context: $context + [
                    'calculated_at' => new DateTimeImmutable($date . 'T17:00:00Z'),
                ])->taxAmount)->toBe(1000);
        }
    } finally {
        date_default_timezone_set($timezone);
        config(['app.timezone' => $configured]);
    }
});

it('memoizes rates without an explicit calculation timestamp and refreshes after flushing', function (): void {
    app(InstallCountryTaxAction::class)->execute('VN');
    $zone = TaxZone::query()->where('code', 'VN')->firstOrFail();
    $calculator = app(TaxCalculator::class);
    $memo = new TaxCalculationMemo;
    $context = ['_tax_memo' => $memo, 'prices_include_tax' => false];

    CarbonImmutable::setTestNow(new CarbonImmutable('2026-12-31T16:59:59Z'));

    try {
        expect($calculator->calculateTax(10000, 'reduced', $zone->id, $context)->taxAmount)->toBe(800);
        CarbonImmutable::setTestNow(new CarbonImmutable('2026-12-31T17:00:00Z'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        expect($calculator->calculateTax(10000, 'reduced', $zone->id, $context)->taxAmount)->toBe(800);
        $queries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'tax_rates'));
        expect($queries)->toBeEmpty();

        $memo->flush();
        expect($calculator->calculateTax(10000, 'reduced', $zone->id, $context)->taxAmount)->toBe(1000);
    } finally {
        CarbonImmutable::setTestNow();
        DB::disableQueryLog();
    }
});

it('calculates the new country standard rates in transaction minor units', function (string $country, string $currency, int $rate): void {
    app(InstallCountryTaxAction::class)->execute($country);
    $zone = TaxZone::query()->where('code', $country)->firstOrFail();
    $calculator = app(TaxCalculator::class);
    $context = ['currency' => $currency];
    $inclusive = $calculator->calculateTax(10000 + $rate, 'standard', $zone->id, $context);
    $exclusive = $calculator->calculateTax(10000, 'standard', $zone->id, $context + ['prices_include_tax' => false]);

    expect($inclusive->taxAmount)->toBe($rate)
        ->and($inclusive->includedInPrice)->toBeTrue()
        ->and($inclusive->currency)->toBe($currency)
        ->and($exclusive->taxAmount)->toBe($rate)
        ->and($exclusive->includedInPrice)->toBeFalse();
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

it('calculates the correct tax at each food relief transition', function (string $country, string $class, string $start, string $end, int $ordinary, int $relief): void {
    app(InstallCountryTaxAction::class)->execute($country);
    $zone = TaxZone::query()->where('code', $country)->firstOrFail();
    $calculator = app(TaxCalculator::class);
    $startsAt = new DateTimeImmutable($start);
    $endsAt = new DateTimeImmutable($end);
    $context = ['prices_include_tax' => false];

    foreach ([
        [$startsAt->modify('-1 second'), $ordinary],
        [$startsAt, $relief],
        [$endsAt->modify('-1 second'), $relief],
        [$endsAt, $ordinary],
    ] as [$instant, $expected]) {
        expect($calculator->calculateTax(10000, $class, $zone->id, $context + [
            'calculated_at' => $instant,
        ])->taxAmount)->toBe($expected);
    }
})->with([
    ['SE', 'food', '2026-03-31T22:00:00Z', '2027-12-31T23:00:00Z', 1200, 600],
    ['LV', 'essential-food', '2026-06-30T21:00:00Z', '2027-06-30T21:00:00Z', 2100, 1200],
]);

it('applies Portuguese regional rate bands to the selected place of supply', function (string $state, int $standard, int $intermediate, int $reduced): void {
    app(InstallCountryTaxAction::class)->execute('PT');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'PT', 'state' => $state], 'prices_include_tax' => false, 'currency' => 'EUR'];

    expect($calculator->calculateTax(10000, 'standard', context: $context)->taxAmount)->toBe($standard)
        ->and($calculator->calculateTax(10000, 'reduced-13', context: $context)->taxAmount)->toBe($intermediate)
        ->and($calculator->calculateTax(10000, 'reduced', context: $context)->taxAmount)->toBe($reduced);
})->with([
    ['11', 2300, 1300, 600],
    ['PT-20', 1600, 900, 400],
    ['20', 1600, 900, 400],
    ['Açores', 1600, 900, 400],
    ['PT-30', 2200, 1200, 400],
    ['30', 2200, 1200, 400],
    ['Madeira', 2200, 1200, 400],
]);

it('calculates the scheduled combined Peru hospitality rate at each legal boundary', function (): void {
    app(InstallCountryTaxAction::class)->execute('PE');
    $zone = TaxZone::query()->where('code', 'PE')->firstOrFail();
    $calculator = app(TaxCalculator::class);

    foreach ([
        ['2022-09-01T04:59:59Z', 1800],
        ['2022-09-01T05:00:00Z', 1000],
        ['2025-01-01T04:59:59Z', 1000],
        ['2025-01-01T05:00:00Z', 1000],
        ['2026-01-01T04:59:59Z', 1000],
        ['2026-01-01T05:00:00Z', 1050],
        ['2027-01-01T04:59:59Z', 1050],
        ['2027-01-01T05:00:00Z', 1500],
        ['2028-01-01T04:59:59Z', 1500],
        ['2028-01-01T05:00:00Z', 1800],
    ] as [$instant, $expected]) {
        $context = ['prices_include_tax' => false, 'currency' => 'PEN', 'calculated_at' => new DateTimeImmutable($instant)];

        expect($calculator->calculateTax(10000, 'eligible-hospitality', $zone->id, $context)->taxAmount)->toBe($expected)
            ->and($calculator->calculateTax(10000, 'standard', $zone->id, $context)->taxAmount)->toBe(1800);
    }
});

it('installs and calculates expanded consumption tax presets from canonical geography', function (string $code, string $currency, int $rate): void {
    app(InstallCountryTaxAction::class)->execute($code);

    $result = app(TaxCalculator::class)->calculateTax(10000, context: [
        'address' => ['country' => $code],
        'currency' => $currency,
        'prices_include_tax' => false,
    ]);

    expect($result->taxAmount)->toBe($rate)
        ->and($result->currency)->toBe($currency)
        ->and($result->zoneId)->not->toBeNull();
})->with([
    ['AL', 'ALL', 2000],
    ['BA', 'BAM', 1700],
    ['IS', 'ISK', 2400],
    ['LI', 'CHF', 810],
    ['MD', 'MDL', 2000],
    ['ME', 'EUR', 2100],
    ['MK', 'MKD', 1800],
    ['RS', 'RSD', 2000],
    ['TR', 'TRY', 2000],
    ['UA', 'UAH', 2000],
    ['XK', 'EUR', 1800],
    ['AM', 'AMD', 2000],
    ['AZ', 'AZN', 1800],
    ['GE', 'GEL', 1800],
    ['KZ', 'KZT', 1600],
    ['UZ', 'UZS', 1200],
    ['CN', 'CNY', 1300],
    ['BD', 'BDT', 1500],
    ['MN', 'MNT', 1000],
    ['KE', 'KES', 1600],
    ['NG', 'NGN', 750],
    ['RW', 'RWF', 1800],
    ['UG', 'UGX', 1800],
    ['ZM', 'ZMW', 1600],
    ['MA', 'MAD', 2000],
    ['TN', 'TND', 1900],
    ['CR', 'CRC', 1300],
    ['PY', 'PYG', 1000],
    ['NI', 'NIO', 1500],
    ['BS', 'BSD', 1000],
    ['BB', 'BBD', 1750],
    ['BN', 'BND', 0],
    ['HK', 'HKD', 0],
    ['QA', 'QAR', 0],
    ['AD', 'EUR', 450],
    ['NP', 'NPR', 1300],
    ['LK', 'LKR', 1800],
    ['BY', 'BYN', 2000],
    ['AO', 'AOA', 1400],
    ['BW', 'BWP', 1400],
    ['CV', 'CVE', 1500],
    ['CM', 'XAF', 1925],
    ['CD', 'CDF', 1600],
    ['CI', 'XOF', 1800],
    ['MU', 'MUR', 1500],
    ['NA', 'NAD', 1500],
    ['SN', 'XOF', 1800],
    ['MZ', 'MZN', 1600],
    ['MG', 'MGA', 2000],
    ['MR', 'MRU', 1600],
    ['PG', 'PGK', 1000],
    ['JM', 'JMD', 1500],
    ['LB', 'LBP', 1100],
    ['TD', 'XAF', 1800],
    ['DO', 'DOP', 1800],
    ['EC', 'USD', 1500],
    ['EG', 'EGP', 1400],
    ['SV', 'USD', 1300],
    ['GQ', 'XAF', 1500],
    ['SZ', 'SZL', 1500],
    ['ET', 'ETB', 1500],
    ['GA', 'XAF', 1800],
    ['GT', 'GTQ', 1200],
    ['GY', 'GYD', 1400],
    ['HN', 'HNL', 1500],
    ['IM', 'GBP', 2000],
    ['JE', 'GBP', 500],
    ['JO', 'JOD', 1600],
    ['MM', 'MMK', 500],
    ['PA', 'PAB', 700],
    ['PS', 'ILS', 1600],
    ['LC', 'XCD', 1250],
    ['TT', 'TTD', 1250],
    ['VE', 'VES', 1600],
    ['NC', 'XPF', 1100],
    ['KW', 'KWD', 0],
    ['BM', 'BMD', 0],
    ['KY', 'KYD', 0],
    ['GI', 'GIP', 0],
    ['GL', 'DKK', 0],
    ['MO', 'MOP', 0],
    ['FJ', 'FJD', 1250],
    ['DZ', 'DZD', 1900],
    ['MV', 'MVR', 800],
    ['RU', 'RUB', 2200],
    ['AG', 'XCD', 1700],
    ['BZ', 'BZD', 1250],
    ['BJ', 'XOF', 1800],
    ['BF', 'XOF', 1800],
    ['BI', 'BIF', 1800],
    ['CG', 'XAF', 1890],
    ['CK', 'NZD', 1500],
    ['FO', 'DKK', 2500],
    ['GD', 'XCD', 1500],
    ['GG', 'GBP', 0],
    ['GH', 'GHS', 2000],
    ['KG', 'KGS', 1200],
    ['LY', 'LYD', 0],
    ['MW', 'MWK', 1750],
    ['ML', 'XOF', 1800],
    ['NE', 'XOF', 1900],
    ['PW', 'USD', 1000],
    ['PR', 'USD', 1150],
    ['SC', 'SCR', 1500],
    ['SL', 'SLE', 1500],
    ['SR', 'SRD', 1000],
    ['TG', 'XOF', 1800],
    ['TO', 'TOP', 1500],
    ['VC', 'XCD', 1600],
    ['VU', 'VUV', 1500],
    ['WS', 'WST', 1500],
    ['ZW', 'ZWG', 1550],
    ['BT', 'BTN', 500],
    ['AI', 'XCD', 1300],
    ['CF', 'XAF', 1900],
    ['DJ', 'DJF', 1000],
    ['DM', 'XCD', 1500],
    ['GM', 'GMD', 1500],
    ['GN', 'GNF', 1800],
    ['GW', 'XOF', 1900],
    ['GP', 'EUR', 850],
    ['MQ', 'EUR', 850],
    ['RE', 'EUR', 850],
    ['PF', 'XPF', 1600],
    ['KI', 'AUD', 1250],
    ['NU', 'NZD', 1250],
    ['NR', 'AUD', 0],
    ['KN', 'XCD', 1700],
    ['MC', 'EUR', 2000],
    ['CW', 'XCG', 600],
    ['AX', 'EUR', 2550],
    ['AW', 'AWG', 700],
    ['HT', 'HTG', 1000],
    ['LS', 'LSL', 1500],
    ['ST', 'STN', 1500],
    ['SX', 'XCG', 500],
    ['FK', 'FKP', 0],
    ['SD', 'SDG', 1700],
    ['TM', 'TMT', 1500],
    ['TV', 'AUD', 700],
    ['VG', 'USD', 0],
    ['YE', 'YER', 500],
    ['KM', 'KMF', 1000],
    ['MF', 'EUR', 400],
]);

it('calculates Pakistan federal goods but refuses unconfigured standard or service rates', function (): void {
    app(InstallCountryTaxAction::class)->execute('PK');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'PK'], 'currency' => 'PKR'];

    expect($calculator->calculateTax(10000, 'goods-standard', context: $context)->taxAmount)->toBe(1800)
        ->and(fn () => $calculator->calculateTax(10000, 'standard', context: $context))->toThrow(InvalidArgumentException::class);
});

it('does not turn unmatched sourcing geography into an implicit zero or foreign default rate', function (): void {
    app(InstallCountryTaxAction::class)->execute('SG', true);
    $calculator = app(TaxCalculator::class);

    expect(fn () => $calculator->calculateTax(10000, context: ['address' => ['country' => 'AF']]))
        ->toThrow(TaxZoneNotFoundException::class)
        ->and(fn () => $calculator->calculateTax(10000, context: ['address' => ['country' => 'DE']]))
        ->toThrow(TaxZoneNotFoundException::class);
});

it('calculates both sides of a scheduled national consumption tax transition', function (string $code, string $currency, string $boundary, int $before, int $after): void {
    app(InstallCountryTaxAction::class)->execute($code);
    $calculator = app(TaxCalculator::class);
    $instant = new DateTimeImmutable($boundary);
    $context = ['address' => ['country' => $code], 'currency' => $currency, 'prices_include_tax' => false];

    expect($calculator->calculateTax(10000, context: $context + ['calculated_at' => $instant->modify('-1 second')])->taxAmount)->toBe($before)
        ->and($calculator->calculateTax(10000, context: $context + ['calculated_at' => $instant])->taxAmount)->toBe($after);
})->with([
    ['TJ', 'TJS', '2026-12-31T19:00:00Z', 1400, 1300],
    ['LR', 'LRD', '2027-01-01T00:00:00Z', 1300, 1500],
]);

it('rejects missing rates in manually configured jurisdictions', function (string $code): void {
    app(InstallCountryTaxAction::class)->execute($code);
    $calculator = app(TaxCalculator::class);

    expect(fn () => $calculator->calculateTax(10000, context: ['address' => ['country' => $code]]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'BR',
    'BQ',
    'IQ',
    'TZ',
    'SM',
    'GF',
    'YT',
    'CX',
    'CC',
    'NF',
    'TL',
    'SB',
    'GU',
    'VI',
    'SJ',
    'BV',
    'MS',
    'TC',
    'AF',
    'ER',
    'MH',
    'FM',
    'SO',
    'AS',
    'AQ',
    'IO',
    'CU',
    'TF',
    'HM',
    'IR',
    'KP',
    'MP',
    'PN',
    'SH',
    'PM',
    'BL',
    'GS',
    'SS',
    'SY',
    'TK',
    'UM',
    'VA',
    'WF',
    'EH',
]);

it('allows explicit merchant rates in a complex jurisdiction without assuming a national default', function (): void {
    app(InstallCountryTaxAction::class)->execute('BR');
    $zone = TaxZone::query()->where('code', 'BR')->firstOrFail();
    TaxRate::query()->create(['zone_id' => $zone->id, 'name' => 'Reviewed merchant rate', 'rate' => 1234, 'tax_class' => 'standard']);

    expect(app(TaxCalculator::class)->calculateTax(10000, context: ['address' => ['country' => 'BR'], 'prices_include_tax' => false])->taxAmount)->toBe(1234);
});

it('uses the canonical Pakistan province for services without replacing federal goods tax', function (string $province, string $taxClass, int $rate): void {
    app(InstallCountryTaxAction::class)->execute('PK');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'PK', 'state' => $province], 'currency' => 'PKR'];

    expect($calculator->calculateTax(10000, $taxClass, context: $context)->taxAmount)->toBe($rate)
        ->and($calculator->calculateTax(10000, 'goods-standard', context: $context)->taxAmount)->toBe(1800)
        ->and(fn () => $calculator->calculateTax(10000, 'standard', context: $context))->toThrow(InvalidArgumentException::class);
})->with([
    ['BA', 'services-standard', 1500],
    ['KP', 'services-standard', 1500],
    ['PB', 'services-standard', 1600],
    ['SD', 'services-standard', 1500],
    ['IS', 'listed-services-standard', 1500],
]);

it('does not assume provincial service tax when the Pakistan province is absent or not preset', function (): void {
    app(InstallCountryTaxAction::class)->execute('PK');
    $calculator = app(TaxCalculator::class);

    foreach ([['country' => 'PK'], ['country' => 'PK', 'state' => 'GB'], ['country' => 'PK', 'state' => 'JK']] as $address) {
        expect(fn () => $calculator->calculateTax(10000, 'services-standard', context: ['address' => $address]))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('calculates explicitly selected US state baselines using canonical Addressing states', function (string $state, int $amount): void {
    app(InstallCountryTaxAction::class)->execute('US');
    $context = ['address' => ['country' => 'US', 'state' => $state], 'currency' => 'USD'];

    expect(app(TaxCalculator::class)->calculateTax(10000, 'state-baseline', context: $context)->taxAmount)->toBe($amount);
})->with([
    ['CA', 725],
    ['TX', 625],
    ['MN', 688],
    ['AK', 0],
]);

it('requires a state for the explicitly selected US state baseline', function (): void {
    app(InstallCountryTaxAction::class)->execute('US');

    expect(fn () => app(TaxCalculator::class)->calculateTax(10000, 'state-baseline', context: ['address' => ['country' => 'US']]))
        ->toThrow(InvalidArgumentException::class);
});

it('applies the scheduled District of Columbia state baseline transition', function (): void {
    app(InstallCountryTaxAction::class)->execute('US');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'US', 'state' => 'DC'], 'currency' => 'USD'];

    expect($calculator->calculateTax(10000, 'state-baseline', context: $context + ['calculated_at' => new DateTimeImmutable('2027-10-01T03:59:59Z')])->taxAmount)->toBe(600)
        ->and($calculator->calculateTax(10000, 'state-baseline', context: $context + ['calculated_at' => new DateTimeImmutable('2027-10-01T04:00:00Z')])->taxAmount)->toBe(700);
});

it('calculates regional Tanzania VAT only after sourcing a canonical state', function (string $state, string $class, int $rate): void {
    app(InstallCountryTaxAction::class)->execute('TZ');

    expect(app(TaxCalculator::class)->calculateTax(10000, $class, context: ['address' => ['country' => 'TZ', 'state' => $state], 'currency' => 'TZS'])->taxAmount)->toBe($rate);
})->with([
    ['02', 'standard', 1800],
    ['15', 'standard', 1500],
    ['06', 'standard', 1500],
    ['11', 'listed-services', 1800],
]);

it('calculates island-specific Caribbean Netherlands ABB only for explicit supply classes', function (string $state, string $class, int $rate): void {
    app(InstallCountryTaxAction::class)->execute('BQ');

    expect(app(TaxCalculator::class)->calculateTax(10000, $class, context: ['address' => ['country' => 'BQ', 'state' => $state], 'currency' => 'USD'])->taxAmount)->toBe($rate);
})->with([
    ['BO', 'eligible-goods', 800],
    ['BO', 'eligible-services', 600],
    ['SA', 'eligible-goods', 600],
    ['SE', 'eligible-services', 400],
    ['BO', 'insurance', 700],
    ['SE', 'insurance', 500],
]);

it('rejects a missing US merchant standard rate instead of returning an implicit zero', function (): void {
    app(InstallCountryTaxAction::class)->execute('US');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'US', 'state' => 'CA'], 'currency' => 'USD'];

    expect(fn () => $calculator->calculateTax(10000, context: $context))->toThrow(InvalidArgumentException::class);

    $zone = TaxZone::query()->where('code', 'US-CA')->firstOrFail();
    TaxRate::query()->create(['zone_id' => $zone->id, 'name' => 'Explicit no-collection decision', 'tax_class' => 'standard', 'rate' => 0]);

    expect($calculator->calculateTax(10000, context: $context)->taxAmount)->toBe(0);
});

it('calculates Indian GST components from trusted canonical sourcing', function (string $origin, string $destination, string $class, int $amount, array $components): void {
    app(InstallCountryTaxAction::class)->execute('IN');
    $context = [
        'supplier_tax_address' => ['country' => 'IN', 'state' => $origin],
        'tax_address' => ['country' => 'IN', 'state' => $destination],
        'india_domestic_supply_confirmed' => true,
        'currency' => 'INR',
        'prices_include_tax' => false,
    ];
    $result = app(TaxCalculator::class)->calculateTax(10000, $class, context: $context);
    $actual = array_column($result->breakdown, 'name');
    sort($actual);
    sort($components);

    expect($result->taxAmount)->toBe($amount)
        ->and($result->ratePercentage)->toEqual($amount)
        ->and($actual)->toBe($components);
})->with([
    ['MH', 'MH', 'intra-state-standard', 1800, ['CGST', 'SGST']],
    ['DL', 'DL', 'intra-state-reduced', 500, ['CGST', 'SGST']],
    ['CH', 'CH', 'intra-ut-standard', 1800, ['CGST', 'UTGST']],
    ['MH', 'DL', 'inter-state-standard', 1800, ['IGST']],
    ['MH', 'DL', 'inter-state-demerit', 4000, ['IGST']],
]);

it('rejects ambiguous or incorrectly classified Indian GST supplies', function (): void {
    app(InstallCountryTaxAction::class)->execute('IN');
    $calculator = app(TaxCalculator::class);
    $context = ['supplier_tax_address' => ['country' => 'IN', 'state' => 'MH'], 'tax_address' => ['country' => 'IN', 'state' => 'DL'], 'india_domestic_supply_confirmed' => true];

    expect(fn () => $calculator->calculateTax(10000, 'standard', context: $context))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateTax(10000, 'intra-state-standard', context: $context))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateTax(10000, 'inter-state-standard', context: array_replace($context, ['india_domestic_supply_confirmed' => false])))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateTax(10000, 'inter-state-standard', context: array_replace($context, ['supplier_tax_address' => ['country' => 'IN']])))->toThrow(InvalidArgumentException::class);
});

it('calculates Indian shipping using an explicit trusted supply class', function (): void {
    app(InstallCountryTaxAction::class)->execute('IN');
    $calculator = app(TaxCalculator::class);
    $context = [
        'supplier_tax_address' => ['country' => 'IN', 'state' => 'MH'],
        'tax_address' => ['country' => 'IN', 'state' => 'DL'],
        'india_domestic_supply_confirmed' => true,
        'currency' => 'INR',
        'prices_include_tax' => false,
    ];

    expect($calculator->calculateShippingTax(10000, context: $context + ['shipping_tax_class' => 'inter-state-reduced'])->taxAmount)->toBe(500)
        ->and(fn () => $calculator->calculateShippingTax(10000, context: $context))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateShippingTax(10000, context: $context + ['shipping_tax_class' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateShippingTax(10000, context: $context + ['shipping_tax_class' => 'intra-state-reduced']))->toThrow(InvalidArgumentException::class);
});

it('calculates Bolivia VAT exactly on gross consideration or the net price after confirmed reform', function (): void {
    app(InstallCountryTaxAction::class)->execute('BO');
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'BO'], 'currency' => 'BOB', 'calculated_at' => new DateTimeImmutable('2026-11-30T12:00:00Z')];

    $gross = $calculator->calculateTax(10000, context: $context + ['bolivia_vat_basis' => 'gross']);
    expect($gross->taxAmount)->toBe(1300)
        ->and($gross->breakdown[0]['tax_base'])->toBe('gross')
        ->and($calculator->calculateTax(8700, context: $context + ['bolivia_vat_basis' => 'gross', 'prices_include_tax' => false])->taxAmount)->toBe(1300)
        ->and($calculator->calculateTax(10000, context: $context + ['bolivia_vat_basis' => 'gross', 'prices_include_tax' => false])->taxAmount)->toBe(1494)
        ->and(fn () => $calculator->calculateTax(10000, context: $context))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $calculator->calculateTax(10000, context: $context + ['bolivia_vat_basis' => 'net']))->toThrow(InvalidArgumentException::class);

    // Synthetic commencement used solely to test the gate, not a statutory date.
    $net = ['bolivia_vat_basis' => 'net', 'bolivia_net_vat_effective_from' => new DateTimeImmutable('2027-02-01T04:00:00Z'), 'prices_include_tax' => false];
    expect(fn () => $calculator->calculateTax(10000, context: $context + $net))->toThrow(InvalidArgumentException::class)
        ->and($calculator->calculateTax(10000, context: array_replace($context, $net, ['calculated_at' => new DateTimeImmutable('2027-02-01T04:00:00Z')]))->taxAmount)->toBe(1300);
});

it('reuses canonical India supplier and destination geography across line items', function (): void {
    app(InstallCountryTaxAction::class)->execute('IN');
    $calculator = app(TaxCalculator::class);
    $context = ['supplier_tax_address' => ['country' => 'IN', 'state' => 'CH'], 'tax_address' => ['country' => 'IN', 'state' => 'CH'], 'india_domestic_supply_confirmed' => true, 'prices_include_tax' => false, '_tax_memo' => new TaxCalculationMemo];
    expect($calculator->calculateTax(10000, 'intra-ut-standard', context: $context)->taxAmount)->toBe(1800);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        for ($i = 0; $i < 20; $i++) {
            expect($calculator->calculateTax(10000, 'intra-ut-standard', context: $context)->taxAmount)->toBe(1800);
        }

        expect(collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'address_countries') || str_contains($query['query'], 'address_states'))->count())->toBe(0);
    } finally {
        DB::disableQueryLog();
    }
});
