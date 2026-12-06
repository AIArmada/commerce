<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\Honduras\HondurasGeographyProvider;

it('uses canonical island department and municipality names with aliases and retired IDs excluded', function (): void {
    $areas = app(HondurasGeographyProvider::class)->addressAreaSource()->areas()->collect()->keyBy->sourceId;

    expect($areas->get('hn:department:islas-de-la-bahia')->name)->toBe('Islas de la Bahía')
        ->and($areas->get('hn:department:islas-de-la-bahia')->code)->toBe('IB')
        ->and($areas->has('hn:department:bay-islands'))->toBeFalse();

    $names = app(HondurasGeographyProvider::class)->areaNames();

    expect($names['hn:department:islas-de-la-bahia'][0]['name'])->toBe('Bay Islands');

    expect($areas->get('hn:municipality:cantarranas')->name)->toBe('Cantarranas')
        ->and($areas->has('hn:municipality:san-juan-de-flores'))->toBeFalse();

    expect($areas->get('hn:municipality:taulabe')->name)->toBe('Taulabé');
});
