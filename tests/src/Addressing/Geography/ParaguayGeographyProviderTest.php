<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\Paraguay\ParaguayGeographyProvider;

it('ships 263 districts and capital district with verified names and department role', function (): void {
    $areas = app(ParaguayGeographyProvider::class)->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($areas)->toHaveCount(281)
        ->and($areas->where('level', '2'))->toHaveCount(263)
        ->and($byId->get('py:district:guayaibi')->name)->toBe('Guayaibí')
        ->and($byId->get('py:district:doctor-botrell')->name)->toBe('Doctor Botrell')
        ->and($byId->get('py:district:san-pedro-de-ycuamandiyu')->name)->toBe('San Pedro de Ycuamandiyú')
        ->and($byId->get('py:district:nueva-asuncion')->parentSourceId)->toBe('py:department:presidente-hayes');

    expect($byId->get('py:capital_district:asuncion')->name)->toBe('Asunción')
        ->and($byId->get('py:capital_district:asuncion')->code)->toBe('ASU')
        ->and($byId->has('py:department:asuncion'))->toBeFalse();

    $roles = app(ParaguayGeographyProvider::class)->areaRoles();

    expect($roles['py:capital_district:asuncion'][0]['role'])->toBe('department');
});
