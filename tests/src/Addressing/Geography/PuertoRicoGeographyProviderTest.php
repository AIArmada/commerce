<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\PuertoRico\PuertoRicoGeographyProvider;
use AIArmada\Addressing\Support\CsvPostalCodeSource;

it('ships Puerto Rico municipalities and barrios with FIPS codes and parent links', function (): void {
    $areas = app(PuertoRicoGeographyProvider::class)->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($areas->where('level', 1))->toHaveCount(78)
        ->and($areas->where('type', 'region'))->toBeEmpty()
        ->and($byId->get('pr:municipality:arecibo')->code)->toBe('013')
        ->and($byId->get('pr:municipality:bayamon')->name)->toBe('Bayamón')
        ->and($byId->get('pr:municipality:bayamon')->code)->toBe('021')
        ->and($byId->get('pr:municipality:caguas')->code)->toBe('025')
        ->and($byId->get('pr:municipality:carolina')->code)->toBe('031')
        ->and($byId->get('pr:municipality:guaynabo')->code)->toBe('061')
        ->and($byId->get('pr:municipality:mayaguez')->code)->toBe('097')
        ->and($byId->get('pr:municipality:ponce')->code)->toBe('113')
        ->and($byId->get('pr:municipality:san-juan')->code)->toBe('127')
        ->and($byId->get('pr:municipality:toa-baja')->code)->toBe('137')
        ->and($byId->get('pr:municipality:trujillo-alto')->code)->toBe('139')
        ->and($byId->has('pr:region:arecibo'))->toBeFalse();

    $mappings = app(PuertoRicoGeographyProvider::class)->stateAreaMappings();

    expect($mappings)->toHaveCount(78);

    foreach (['AR', 'BY', 'CG', 'CL', 'GN', 'MG', 'PO', 'SJ', 'TB', 'TA'] as $retiredCode) {
        expect($mappings)->not->toHaveKey($retiredCode);
    }

    $l2 = $areas->where('level', 2);

    expect($l2)->toHaveCount(901)
        ->and($l2->pluck('parentSourceId')->every(fn ($p) => $byId->has($p)))->toBeTrue()
        ->and($l2->where('type', 'barrio'))->toHaveCount(827)
        ->and($l2->where('type', 'barrio_pueblo'))->toHaveCount(74)
        ->and($byId->get('pr:barrio:santurce')->parentSourceId)->toBe('pr:municipality:san-juan')
        ->and($byId->get('pr:barrio_pueblo:adjuntas')->parentSourceId)->toBe('pr:municipality:adjuntas');
});

it('pins the B20 verify-only postal pass: 177 ZIPs with GN-matching legs, 00938 held', function (): void {
    $dir = __DIR__ . '/../../../../packages/addressing/resources/geography';
    $source = new CsvPostalCodeSource('PR', $dir . '/puerto-rico-postal-codes.csv', $dir . '/puerto-rico-postal-code-areas.csv', 'aiarmada.addressing.puerto-rico');

    $postcodes = $source->postalCodes()->collect();
    $byCode = $postcodes->groupBy->code;

    expect($byCode)->toHaveCount(177)
        ->and($postcodes)->toHaveCount(177);

    $primary = fn (string $code) => $byCode->get($code)->where('isPrimary', true)->first()->areaSourceId;

    expect($primary('00968'))->toBe('pr:municipality:san-juan')
        ->and($primary('00934'))->toBe('pr:municipality:bayamon')
        ->and($primary('00785'))->toBe('pr:municipality:guayanilla')
        ->and($primary('00742'))->toBe('pr:municipality:ceiba')
        ->and($primary('00636'))->toBe('pr:municipality:san-german')
        ->and($primary('00930'))->toBe('pr:municipality:san-juan')
        ->and($primary('00938'))->toBe('pr:municipality:san-juan');
});
