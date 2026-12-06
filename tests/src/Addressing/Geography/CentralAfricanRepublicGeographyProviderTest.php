<?php

declare(strict_types=1);

use AIArmada\Addressing\Geography\CentralAfricanRepublic\CentralAfricanRepublicGeographyProvider;

it('ships 20 prefectures and 85 subprefectures with post-reform names and parents', function (): void {
    $areas = app(CentralAfricanRepublicGeographyProvider::class)->addressAreaSource()->areas()->collect();

    expect($areas->where('level', 1))->toHaveCount(20)
        ->and($areas->where('level', 2))->toHaveCount(85);

    $byId = $areas->keyBy('sourceId');

    expect($byId->has('cf:commune:bangui'))->toBeFalse()
        ->and($byId->get('cf:prefecture:bangui')->type)->toBe('prefecture')
        ->and($byId->has('cf:prefecture:sangha-mbaere'))->toBeFalse()
        ->and($byId->get('cf:economic_prefecture:sangha-mbaere')->type)->toBe('economic_prefecture')
        ->and($byId->get('cf:prefecture:lim-pende')->name)->toBe('Lim-Pendé')
        ->and($byId->get('cf:prefecture:mambere')->name)->toBe('Mambéré')
        ->and($byId->get('cf:prefecture:ouham-fafa')->name)->toBe('Ouham-Fafa');

    $ids = $areas->map->sourceId;

    expect($ids->contains('cf:subprefecture:batangafo'))->toBeFalse()
        ->and($ids->contains('cf:subprefecture:ouham-pende:paoua'))->toBeFalse()
        ->and($ids->contains('cf:subprefecture:ouham-pende:ngaoundaye'))->toBeFalse()
        ->and($ids->contains('cf:subprefecture:prefectures-of-the-central-african-republic'))->toBeFalse();

    $kids = fn (string $p) => $areas->where('parentSourceId', $p)->map->name->sort()->values()->all();

    expect($kids('cf:prefecture:bangui'))->toBe(['Bangui-Centre', 'Bangui-Fleuve', 'Bangui-Kagas', 'Bangui-Rapides'])
        ->and($kids('cf:prefecture:vakaga'))->toBe(['Amdafock', 'Birao', 'Ouanda Djallé', 'Ouandja'])
        ->and($kids('cf:prefecture:lobaye'))->toContain('Moboma')
        ->and($kids('cf:economic_prefecture:nana-grebizi'))->toContain('Nana-Outa')
        ->and($kids('cf:prefecture:haute-kotto'))->toContain('Ouandja-Kotto')
        ->and($kids('cf:prefecture:ouham'))->not->toContain('Batangafo');
});
