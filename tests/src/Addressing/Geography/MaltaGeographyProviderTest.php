<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\Malta\MaltaGeographyProvider;
use AIArmada\Addressing\Support\CsvPostalCodeSource;

it('pins the verified Malta tree of 68 local councils', function (): void {
    $areas = app(MaltaGeographyProvider::class)->addressAreaSource()->areas()->collect();

    expect($areas)->toHaveCount(68)
        ->and($areas->where('type', 'local_council'))->toHaveCount(68)
        ->and($areas->where('level', 1))->toHaveCount(68);

    expect($areas->pluck('code')->sort()->values()->all())->toBe(
        array_map(static fn (int $i): string => sprintf('%02d', $i), range(1, 68))
    );

    $byCode = $areas->keyBy->code;

    expect($byCode->get('06')->name)->toBe('Cospicua')
        ->and($byCode->get('20')->name)->toBe('Senglea')
        ->and($byCode->get('45')->name)->toBe('Victoria')
        ->and($byCode->get('46')->name)->toBe('Rabat')
        ->and($byCode->get('48')->name)->toBe("St. Julian's")
        ->and($byCode->get('51')->name)->toBe("St. Paul's Bay")
        ->and($byCode->get('65')->name)->toBe('Żebbuġ Gozo');
});

it('bundles the 27823 MaltaPost street codes as single-primary council links', function (): void {
    $dir = __DIR__ . '/../../../../packages/addressing/resources/geography';
    $source = new CsvPostalCodeSource('MT', $dir . '/malta-postal-codes.csv', $dir . '/malta-postal-code-areas.csv', 'aiarmada.addressing.malta');

    $postcodes = $source->postalCodes()->collect();

    expect($postcodes)->toHaveCount(27823)
        ->and($postcodes->where('isPrimary', true))->toHaveCount(27823)
        ->and($postcodes->pluck('code')->unique())->toHaveCount(27823)
        ->and($postcodes->every(static fn ($row): bool => (bool) preg_match('/^[A-Z]{3} \\d{4}$/', (string) $row->code)))->toBeTrue();

    $byCode = $postcodes->groupBy->code;
    $primary = static fn (string $code): string => (string) $byCode->get($code)->firstWhere('isPrimary', true)->areaSourceId;

    expect($primary('VLT 1000'))->toBe('mt:local_council:valletta')
        ->and($primary('VLT 1930'))->toBe('mt:local_council:valletta')
        ->and($primary('SLM 1000'))->toBe('mt:local_council:sliema')
        ->and($primary('VCT 1000'))->toBe('mt:local_council:victoria')
        ->and($primary('RBT 1000'))->toBe('mt:local_council:rabat')
        ->and($primary('HMR 1420'))->toBe('mt:local_council:amrun');

    expect($primary('SGN 4011'))->toBe('mt:local_council:san-gwann')
        ->and($primary('PTA 1010'))->toBe('mt:local_council:pieta')
        ->and($primary('RBT 4100'))->toBe('mt:local_council:rabat')
        ->and($primary('XLN 1010'))->toBe('mt:local_council:munxar')
        ->and($primary('MFN 1010'))->toBe('mt:local_council:zebbug-gozo')
        ->and($primary('KMN 1010'))->toBe('mt:local_council:gajnsielem')
        ->and($primary('MSD 1820'))->toBe('mt:local_council:msida')
        ->and($primary('BKR 4010'))->toBe('mt:local_council:birkirkara')
        ->and($primary('KCM 1100'))->toBe('mt:local_council:kercem');

    expect($primary('MEC 0001'))->toBe('mt:local_council:pieta')
        ->and($primary('SPK 1000'))->toBe('mt:local_council:st-julians')
        ->and($primary('SCM 1001'))->toBe('mt:local_council:kalkara')
        ->and($primary('MTP 1001'))->toBe('mt:local_council:marsa')
        ->and($primary('CBD 1010'))->toBe('mt:local_council:birkirkara')
        ->and($primary('CBD 4060'))->toBe('mt:local_council:santa-venera')
        ->and($primary('CBD 5020'))->toBe('mt:local_council:qormi')
        ->and($primary('CBD 5060'))->toBe('mt:local_council:santa-venera');

    expect($byCode->has('GZR 1564'))->toBeFalse()
        ->and($byCode->has('MXK 4084'))->toBeFalse()
        ->and($byCode->has('RBT 4104'))->toBeFalse()
        ->and($byCode->has('RBT 4105'))->toBeFalse()
        ->and($primary('MXK 4081'))->toBe('mt:local_council:marsaxlokk')
        ->and($primary('RBT 4120'))->toBe('mt:local_council:rabat')
        ->and($primary('RBT 4121'))->toBe('mt:local_council:rabat')
        ->and($primary('XBX 1096'))->toBe('mt:local_council:ta-xbiex');

    $counts = $postcodes->where('isPrimary', true)->countBy(static fn ($row): string => (string) $row->areaSourceId);

    expect($counts)->toHaveCount(68)
        ->and($counts->get('mt:local_council:birkirkara'))->toBe(1187)
        ->and($counts->get('mt:local_council:mosta'))->toBe(1170)
        ->and($counts->get('mt:local_council:mdina'))->toBe(59)
        ->and($counts->get('mt:local_council:fontana'))->toBe(57)
        ->and($counts->get('mt:local_council:gzira'))->toBe(252)
        ->and($counts->get('mt:local_council:ta-xbiex'))->toBe(140);
});
