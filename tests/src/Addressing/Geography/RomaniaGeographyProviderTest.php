<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\Romania\RomaniaGeographyProvider;

it('ships the Romanian hierarchy with corrected names and parent links', function (): void {
    $areas = app(RomaniaGeographyProvider::class)->addressAreaSource()->areas()->collect();
    $byId = $areas->keyBy->sourceId;

    expect($byId->get('ro:department:arges')->name)->toBe('Argeș')
        ->and($byId->get('ro:department:arges')->code)->toBe('AG')
        ->and($byId->get('ro:department:arges')->type)->toBe('department')
        ->and($byId->get('ro:department:braila')->name)->toBe('Brăila')
        ->and($byId->get('ro:department:braila')->code)->toBe('BR');

    $l2 = $areas->where('level', 2);

    expect($l2)->toHaveCount(3186)
        ->and($l2->pluck('parentSourceId')->every(fn ($p) => $byId->has($p)))->toBeTrue()
        ->and($l2->where('type', 'commune'))->toHaveCount(2861)
        ->and($l2->where('type', 'town'))->toHaveCount(217)
        ->and($l2->where('type', 'municipality'))->toHaveCount(102)
        ->and($l2->where('type', 'sector'))->toHaveCount(6)
        ->and($byId->get('ro:town:baneasa')->parentSourceId)->toBe('ro:department:constanta')
        ->and($byId->get('ro:sector:sector-1')->code)->toBe('S1');

    expect($byId->get('ro:commune:daia-romana')->name)->toBe('Daia Română')
        ->and($byId->get('ro:commune:darmanesti')->name)->toBe('Dârmănești')
        ->and($byId->get('ro:commune:cluj:sanmartin')->name)->toBe('Sânmărtin')
        ->and($byId->get('ro:commune:galautas')->name)->toBe('Gălăuțaș')
        ->and($byId->get('ro:municipality:piatra-neamt')->name)->toBe('Piatra-Neamț')
        ->and($byId->get('ro:town:piatra-olt')->name)->toBe('Piatra-Olt')
        ->and($byId->get('ro:commune:boldesti-gradistea')->name)->toBe('Boldești-Gradiștea')
        ->and($byId->get('ro:commune:sarmasag')->name)->toBe('Șărmășag')
        ->and($byId->get('ro:commune:tulcea:c-a-rosetti')->name)->toBe('C.A. Rosetti')
        ->and($byId->get('ro:commune:i-c-bratianu')->name)->toBe('I.C. Brătianu')
        ->and($byId->get('ro:commune:tulcea:smardan')->name)->toBe('Smârdan')
        ->and($byId->get('ro:commune:selaru-dambovita')->name)->toBe('Șelaru')
        ->and($byId->get('ro:commune:alexandru-ioan-cuza')->name)->toBe('Alexandru I. Cuza')
        ->and($byId->get('ro:commune:padina-mare')->name)->toBe('Pădina')
        ->and($byId->get('ro:municipality:rosiorii-de-vede')->name)->toBe('Roșiori de Vede')
        ->and($byId->get('ro:commune:baidaud')->name)->toBe('Beidaud')
        ->and($byId->get('ro:commune:mihai-kogalniceanu')->name)->toBe('Mihail Kogălniceanu')
        ->and($byId->get('ro:municipality:bucharest')->name)->toBe('Bucharest')
        ->and($byId->get('ro:commune:petreu')->name)->toBe('Petreu');
});
