<?php

declare(strict_types=1);

use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\EuCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\GenericCountryTaxSystem;
use AIArmada\Tax\Countries\Systems\MalaysiaTaxSystem;
use AIArmada\Tax\Data\TaxSystemType;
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

it('publishes source and review status for each bundled country', function (): void {
    $registry = app(TaxCountryRegistry::class);

    foreach ($registry->availableCodes() as $code) {
        $review = $registry->bundledReview($code);
        expect($review)->not->toBeNull();

        expect($review['reviewed_on'] ?? null)->toMatch('/^\d{4}-\d{2}-\d{2}$/D')
            ->and($review['sources'] ?? [])->not->toBeEmpty();

        foreach ($review['sources'] ?? [] as $source) {
            expect($source)->toStartWith('https://');
        }
    }

    expect($registry->bundledReview(' us ')['coverage'] ?? null)->toBe('state-baseline-preset')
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

it('validates the documented eleven digit Peruvian RUC format', function (): void {
    $system = app(TaxCountryRegistry::class)->forCountry('PE');

    expect($system->validateTaxId('20123456789'))->toBeTrue()
        ->and($system->validateTaxId('1234567890'))->toBeFalse()
        ->and($system->validateTaxId('A0123456789'))->toBeFalse();
});

it('keeps every bundled preset structurally consistent with its source catalog and rate windows', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $codes = $registry->availableCodes();
    $catalog = require dirname(__DIR__, 5) . '/packages/tax/resources/country-reviews.php';

    expect($codes)->toHaveCount(249)
        ->and(array_diff($codes, array_keys($catalog)))->toBeEmpty()
        ->and(array_diff(array_keys($catalog), $codes))->toBeEmpty();

    foreach ($registry->all() as $code => $system) {
        $preset = $system->preset();
        expect($preset)->not->toBeNull();

        $classes = array_column($preset->classes, 'slug');
        $zones = array_column($preset->zones, 'code');
        expect(array_unique($classes))->toBe($classes, $code . ' has duplicate classes')
            ->and(array_unique($zones))->toBe($zones, $code . ' has duplicate zones')
            ->and($zones)->toContain($code);

        foreach ($preset->zones as $zone) {
            expect($zone['country_code'])->toBe($code);
        }

        $groups = [];

        foreach ($preset->rates as $rate) {
            expect($zones)->toContain($rate['zone_code'])
                ->and($classes)->toContain($rate['tax_class'])
                ->and($rate['rate'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(10000);

            // Canadian and Indian component taxes intentionally run in parallel.
            $key = $rate['zone_code'] . '|' . $rate['tax_class'] . (in_array($code, ['CA', 'IN'], true) ? '|' . $rate['name'] : '');
            $from = isset($rate['effective_from']) ? (new DateTimeImmutable($rate['effective_from']))->getTimestamp() : PHP_INT_MIN;
            $until = isset($rate['effective_until']) ? (new DateTimeImmutable($rate['effective_until']))->getTimestamp() : PHP_INT_MAX;

            expect($from)->toBeLessThan($until);
            $groups[$key][] = [$from, $until];
        }

        foreach ($groups as $key => $windows) {
            sort($windows);
            expect($windows[0][0])->toBe(PHP_INT_MIN, $key . ' has an uncovered initial window');
            $end = $windows[0][1];

            foreach (array_slice($windows, 1) as [$from, $until]) {
                expect($from)->toBe($end, $key . ' has a gap or overlap');
                $end = $until;
            }

            expect($end)->toBe(PHP_INT_MAX, $key . ' has an uncovered final window');
        }
    }
});

it('registers region-only tax classes and reuses immutable country presets', function (): void {
    $system = new DataCountryTaxSystem('ZZ', [
        'name' => 'Example',
        'type' => 'vat',
        'currency' => 'USD',
        'tax_id_label' => 'Tax ID',
        'prices_include_tax' => false,
        'shipping_taxable' => true,
        'rates' => ['standard' => 1000],
        'regions' => [
            'ZZ-A' => ['name' => 'Example region', 'state_code' => 'A', 'rates' => ['regional-only' => 500]],
        ],
    ]);

    $preset = $system->preset();

    expect($system->preset())->toBe($preset)
        ->and(array_column($preset->classes, 'slug'))->toContain('regional-only');

    $registry = app(TaxCountryRegistry::class);

    foreach (['CA', 'MY', 'US', 'SG'] as $code) {
        $country = $registry->forCountry($code);
        expect($country->preset())->toBe($country->preset());
    }
});

it('registers expanded national consumption tax baselines', function (string $code, string $currency, int $rate): void {
    $system = app(TaxCountryRegistry::class)->forCountry($code);

    expect($system->countryCode())->toBe($code)
        ->and($system->currency())->toBe($currency)
        ->and(collect($system->preset()?->rates)->firstWhere('tax_class', 'standard')['rate'] ?? null)->toBe($rate);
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

it('represents Pakistan federal goods separately from provincial service classes', function (): void {
    $system = app(TaxCountryRegistry::class)->forCountry('PK');
    $rates = collect($system->preset()?->rates);

    expect($rates->firstWhere('tax_class', 'goods-standard')['rate'] ?? null)->toBe(1800)
        ->and($rates->firstWhere('tax_class', 'standard'))->toBeNull()
        ->and($rates->where('tax_class', 'services-standard')->pluck('rate', 'zone_code')->all())->toBe(['PK-BA' => 1500, 'PK-KP' => 1500, 'PK-PB' => 1600, 'PK-SD' => 1500])
        ->and($rates->where('tax_class', 'listed-services-standard')->first()['zone_code'])->toBe('PK-IS');
});

it('preserves the scheduled national consumption tax transitions', function (string $code, string $boundary, int $before, int $after): void {
    $rates = collect(app(TaxCountryRegistry::class)->forCountry($code)->preset()?->rates)->where('tax_class', 'standard')->values();

    expect($rates->pluck('rate')->all())->toBe([$before, $after])
        ->and($rates[0]['effective_until'])->toBe($boundary)
        ->and($rates[1]['effective_from'])->toBe($boundary);
})->with([
    ['TJ', '2026-12-31T19:00:00Z', 1400, 1300],
    ['LR', '2027-01-01T00:00:00Z', 1300, 1500],
]);

it('publishes complex jurisdictions without inventing a default rate', function (string $code): void {
    $registry = app(TaxCountryRegistry::class);
    $system = $registry->forCountry($code);

    expect($registry->bundledReview($code)['coverage'] ?? null)->toBe('manual-configuration')
        ->and($system->preset())->not->toBeNull()
        ->and(collect($system->preset()?->rates)->firstWhere('tax_class', 'standard'))->toBeNull();
})->with([
    'BR',
    'IQ',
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
    'IR',
    'MP',
    'PM',
    'SH',
    'SS',
    'AS',
    'BL',
]);

it('records reviewed scope without asserting an unverified tax rate', function (string $code): void {
    $registry = app(TaxCountryRegistry::class);
    $system = $registry->forCountry($code);
    $review = $registry->bundledReview($code);

    expect($system->preset()?->rates)->toBe([])
        ->and($review['coverage'] ?? null)->toBe('manual-configuration')
        ->and($review['reviewed_on'])->not->toBeNull()
        ->and($review['sources'])->not->toBeEmpty();
})->with([
    'AQ',
    'IO',
    'KP',
    'GS',
    'SY',
    'UM',
    'EH',
]);

it('requires every canonical jurisdiction to have a sourced scope review', function (): void {
    $registry = app(TaxCountryRegistry::class);

    foreach ($registry->geographicCoverage() as $row) {
        expect($row['reviewed_on'])->not->toBeNull()
            ->and($registry->bundledReview($row['code'])['sources'] ?? [])->not->toBeEmpty();
    }
});

it('provides explicit state-level US baselines without a federal standard rate', function (): void {
    $preset = app(TaxCountryRegistry::class)->forCountry('US')->preset();
    $rates = collect($preset?->rates);

    expect($rates->where('tax_class', 'standard'))->toBeEmpty()
        ->and($rates->where('tax_class', 'state-baseline')->pluck('zone_code')->unique()->count())->toBe(51)
        ->and($rates->firstWhere('zone_code', 'US-CA')['rate'])->toBe(725)
        ->and($rates->firstWhere('zone_code', 'US-MN')['rate'])->toBe(687.5)
        ->and($rates->firstWhere('zone_code', 'US-AK')['rate'])->toBe(0)
        ->and($rates->where('zone_code', 'US-DC')->pluck('rate')->values()->all())->toBe([600, 700]);
});

it('ships only region-sourced Tanzanian and Caribbean Netherlands rates', function (string $country, int $regions): void {
    $registry = app(TaxCountryRegistry::class);
    $preset = $registry->forCountry($country)->preset();

    expect($registry->bundledReview($country)['coverage'])->toBe('regional-sourcing-preset')
        ->and(collect($preset->zones)->whereNotNull('state_code')->count())->toBe($regions)
        ->and(collect($preset->rates)->where('zone_code', $country))->toBeEmpty();
})->with([
    ['TZ', 31],
    ['BQ', 3],
]);

it('replaces the combined India GST baseline with explicit component classes', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $system = $registry->forCountry('IN');
    $rates = collect($system->preset()->rates);

    expect($registry->bundledReview('IN')['coverage'])->toBe('component-sourcing-preset')
        ->and($rates->where('tax_class', 'standard'))->toBeEmpty()
        ->and($rates->where('tax_class', 'intra-state-standard')->pluck('rate', 'name')->all())->toBe(['CGST' => 900, 'SGST' => 900])
        ->and($rates->where('tax_class', 'intra-ut-reduced')->pluck('rate', 'name')->all())->toBe(['CGST' => 250, 'UTGST' => 250])
        ->and($rates->where('tax_class', 'inter-state-demerit')->pluck('rate', 'name')->all())->toBe(['IGST' => 4000]);
});

it('registers Bolivia statutory VAT without guessing the reform commencement date', function (): void {
    $registry = app(TaxCountryRegistry::class);
    $system = $registry->forCountry('BO');

    expect($registry->bundledReview('BO')['coverage'])->toBe('explicit-basis-preset')
        ->and($system->preset()->rates[0]['rate'])->toBe(1300)
        ->and($system->preset()->rates[0])->not->toHaveKey('effective_from');
});
