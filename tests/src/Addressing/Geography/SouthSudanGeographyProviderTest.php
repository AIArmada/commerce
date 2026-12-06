<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\SouthSudan\SouthSudanGeographyProvider;

it('ships 10 states and 84 counties with verified names and parent links', function (): void {
    $areas = app(SouthSudanGeographyProvider::class)->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($byId->get('ss:state:jonglei')->name)->toBe('Jonglei')
        ->and($byId->get('ss:state:jonglei')->code)->toBe('JG')
        ->and($byId->get('ss:state:jonglei')->type)->toBe('state')
        ->and($byId->has('ss:state:jonglei-state'))->toBeFalse();

    $l2 = $areas->where('level', 2);

    expect($areas->where('level', 1))->toHaveCount(10)
        ->and($l2)->toHaveCount(84)
        ->and($l2->pluck('parentSourceId')->every(fn ($p) => $byId->has($p)))->toBeTrue()
        ->and($byId->has('ss:county:districts-of-sudan'))->toBeFalse()
        ->and($byId->has('ss:county:states-of-south-sudan'))->toBeFalse()
        ->and($byId->has('ss:county:lopa'))->toBeFalse()
        ->and($byId->has('ss:county:adior'))->toBeFalse();

    expect($areas->where('parentSourceId', 'ss:state:central-equatoria'))->toHaveCount(6)
        ->and($areas->where('parentSourceId', 'ss:state:eastern-equatoria'))->toHaveCount(8)
        ->and($areas->where('parentSourceId', 'ss:state:jonglei'))->toHaveCount(16)
        ->and($areas->where('parentSourceId', 'ss:state:lakes'))->toHaveCount(8)
        ->and($areas->where('parentSourceId', 'ss:state:northern-bahr-el-ghazal'))->toHaveCount(5)
        ->and($areas->where('parentSourceId', 'ss:state:unity'))->toHaveCount(9)
        ->and($areas->where('parentSourceId', 'ss:state:upper-nile'))->toHaveCount(13)
        ->and($areas->where('parentSourceId', 'ss:state:warrap'))->toHaveCount(6)
        ->and($areas->where('parentSourceId', 'ss:state:western-bahr-el-ghazal'))->toHaveCount(3)
        ->and($areas->where('parentSourceId', 'ss:state:western-equatoria'))->toHaveCount(10);

    expect($byId->get('ss:county:verteth')->name)->toBe('Verteth')
        ->and($byId->get('ss:county:verteth')->parentSourceId)->toBe('ss:state:jonglei')
        ->and($byId->has('ss:county:vertet-county'))->toBeFalse()
        ->and($byId->get('ss:county:pariang')->name)->toBe('Pariang')
        ->and($byId->get('ss:county:pariang')->parentSourceId)->toBe('ss:state:unity')
        ->and($byId->has('ss:county:panrieng'))->toBeFalse()
        ->and($byId->get('ss:county:makal')->name)->toBe('Makal')
        ->and($byId->get('ss:county:akoka')->name)->toBe('Akoka');
});
