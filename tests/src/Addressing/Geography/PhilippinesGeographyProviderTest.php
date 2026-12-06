<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressAreaData;
use AIArmada\Addressing\Geography\Philippines\PhilippinesGeographyProvider;
use AIArmada\Addressing\Support\CsvPostalCodeSource;

it('ships the Philippine hierarchy with verified names and parent links', function (): void {
    $provider = app(PhilippinesGeographyProvider::class);
    $areas = $provider->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($areas)->toHaveCount(43750)
        ->and($byId)->toHaveCount($areas->count())
        ->and($areas->where('level', 1))->toHaveCount(83);

    $l2 = $areas->where('level', 2);

    expect($l2)->toHaveCount(1656)
        ->and($l2->pluck('parentSourceId')->every(fn ($p) => $byId->has($p) && $byId->get($p)->level === 1))->toBeTrue()
        ->and($l2->where('type', 'city'))->toHaveCount(149)
        ->and($l2->where('type', 'municipality'))->toHaveCount(1493)
        ->and($l2->where('type', 'sub_municipality'))->toHaveCount(14)
        ->and($byId->get('ph:sub_municipality:tondo-i-ii')->parentSourceId)->toBe('ph:region:national-capital-region');

    $l3 = $areas->where('level', 3);

    expect($l3)->toHaveCount(42011)
        ->and($l3->pluck('parentSourceId')->every(fn ($p) => $byId->has($p) && $byId->get($p)->level === 2))->toBeTrue()
        ->and($byId->get('ph:barangay:50th-district')->parentSourceId)->toBe('ph:city:city-of-ozamiz');

    expect($byId->get('ph:barangay:araceli:sto-nino')->name)->toBe('Santo Niño')
        ->and($byId->get('ph:barangay:abra-de-ilog:sta-maria')->name)->toBe('Santa Maria')
        ->and($byId->get('ph:barangay:mangingisda')->name)->toBe('Barangay ng mga Mangingisda')
        ->and($byId->get('ph:barangay:city-of-calaca:san-rafael')->name)->toBe('San Rafael')
        ->and($byId->get('ph:barangay:lubusan')->name)->toBe('Lubusan')
        ->and($byId->get('ph:municipality:sanchez-mira')->name)->toBe('Sanchez-Mira');
});

it('validates all Philippine metadata and state mappings without database seeding', function (): void {
    $provider = app(PhilippinesGeographyProvider::class);
    $areas = $provider->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy('sourceId');
    $roles = $provider->areaRoles();
    $names = $provider->areaNames();
    $relationships = $provider->areaRelationships();
    $expectedRelationships = $areas->whereNotNull('parentSourceId')->keyBy('sourceId');
    $states = array_column($provider->stateSeedData()->states, 'name', 'code');
    $topLevel = $areas->where('level', 1)->keyBy('code');

    expect($roles)->toHaveCount($byId->count())
        ->and(array_diff_key($roles, $byId->all()))->toBe([])
        ->and(array_diff_key($names, $byId->all()))->toBe([])
        ->and($relationships)->toHaveCount($expectedRelationships->count())
        ->and(array_diff_key($relationships, $expectedRelationships->all()))->toBe([])
        ->and($provider->stateAreaMappings())->toHaveCount($topLevel->count());

    expect($areas->every(static function (AddressAreaData $area) use ($roles, $relationships): bool {
        $role = match ($area->type) {
            'province', 'region' => 'province',
            'city', 'municipality', 'sub_municipality' => 'municipality',
            'barangay' => 'barangay',
            default => null,
        };

        if (($roles[$area->sourceId] ?? []) !== [['role' => $role, 'country_code' => 'PH', 'is_primary' => true]]) {
            return false;
        }

        $expected = $area->parentSourceId === null ? [] : [[
            'parent_source_id' => $area->parentSourceId,
            'relationship_type' => 'contains',
            'hierarchy_type' => 'administrative',
        ]];

        return ($relationships[$area->sourceId] ?? []) === $expected;
    }))->toBeTrue();

    foreach ($provider->stateAreaMappings() as $stateCode => $mapping) {
        $area = $topLevel->get($mapping['area_code']);

        expect($states)->toHaveKey($stateCode)
            ->and($area)->toBeInstanceOf(AddressAreaData::class)
            ->and($area->source)->toBe($mapping['source'])
            ->and($area->level)->toBe($mapping['area_level']);
    }

    expect($names['ph:province:samar'])->toContain(['name' => 'Western Samar', 'name_type' => 'alternative']);
});

it('pins the B22 postal pass: 15 drops, 2 relegs, 2222 add', function (): void {
    $dir = __DIR__ . '/../../../../packages/addressing/resources/geography';
    $source = new CsvPostalCodeSource('PH', $dir . '/philippines-postal-codes.csv', $dir . '/philippines-postal-code-areas.csv', 'aiarmada.addressing.philippines');

    $postcodes = $source->postalCodes()->collect();
    $byCode = $postcodes->groupBy->code;

    expect($byCode)->toHaveCount(1919)
        ->and($postcodes)->toHaveCount(1919);

    foreach (['0905', '1099', '2566', '4532', '6088', '6099', '8103', '8108', '8109', '8110', '8111', '8114', '8115', '8116', '8117'] as $dropped) {
        expect($byCode->has($dropped))->toBeFalse();
    }

    $primary = fn (string $code) => $byCode->get($code)->where('isPrimary', true)->first()->areaSourceId;

    expect($primary('9610'))->toBe('ph:province:maguindanao-del-sur')
        ->and($primary('9612'))->toBe('ph:province:maguindanao-del-sur')
        ->and($primary('2222'))->toBe('ph:province:zambales')
        ->and($primary('1045'))->toBe('ph:region:national-capital-region')
        ->and($primary('8016'))->toBe('ph:province:davao-del-sur');
});
