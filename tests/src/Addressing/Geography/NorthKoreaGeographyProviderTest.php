<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\NorthKorea\NorthKoreaGeographyProvider;

it('ships 13 first-level units and 179 districts with verified codes and parents', function (): void {
    $areas = app(NorthKoreaGeographyProvider::class)->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($areas->where('level', 1))->toHaveCount(13)
        ->and($byId->get('kp:capital_city:pyongyang')->code)->toBe('01')
        ->and($byId->get('kp:province:ryanggang')->code)->toBe('10')
        ->and($byId->get('kp:special_city:rason')->code)->toBe('13')
        ->and($byId->get('kp:special_city:nampo')->code)->toBe('14')
        ->and($byId->get('kp:special_city:kaesong')->code)->toBe('15')
        ->and($areas->where('level', 2)->where('parentSourceId', 'kp:special_city:kaesong'))->toHaveCount(0)
        ->and($areas->where('level', 2)->where('parentSourceId', 'kp:special_city:rason'))->toHaveCount(0);

    expect($byId->get('kp:special_city:nampo')->name)->toBe('Nampo')
        ->and($byId->has('kp:metropolitan_city:nampho'))->toBeFalse()
        ->and($byId->has('kp:metropolitan_city:kaesong'))->toBeFalse();

    $l2 = $areas->where('level', 2);

    expect($l2)->toHaveCount(179)
        ->and($l2->pluck('parentSourceId')->every(fn ($p) => $byId->has($p)))->toBeTrue()
        ->and($l2->where('parentSourceId', 'kp:province:north-pyongan'))->toHaveCount(25)
        ->and($l2->where('parentSourceId', 'kp:special_city:nampo'))->toHaveCount(6)
        ->and($l2->where('parentSourceId', 'kp:capital_city:pyongyang'))->toHaveCount(3)
        ->and($byId->get('kp:district:nampo-city')->code)->toBe('KP1102')
        ->and($byId->get('kp:district:south-pyongan:unsan')->parentSourceId)->toBe('kp:province:south-pyongan');
});
