<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Fixtures;

use AIArmada\Addressing\Data\AddressAreaData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Geography\Canada\CanadaGeographyProvider;
use AIArmada\Addressing\Geography\Malaysia\MalaysiaGeographyProvider;
use AIArmada\Addressing\Geography\Portugal\PortugalGeographyProvider;
use AIArmada\Addressing\Geography\UnitedStates\UnitedStatesGeographyProvider;
use Illuminate\Support\Str;

final class TaxGeography
{
    /** @var list<array{country_code: string, state_code: string, name: string}>|null */
    private static ?array $regionalStates = null;

    public static function seed(): void
    {
        static $countries = null;
        static $malaysiaAreas = null;

        $countries ??= json_decode((string) file_get_contents(__DIR__ . '/../../../packages/addressing/resources/data/countries.json'), true, flags: JSON_THROW_ON_ERROR);
        $existing = AddressCountry::query()->pluck('iso2')->all();
        $rows = [];

        foreach ($countries as $country) {
            if (! in_array($country['iso2'], $existing, true)) {
                $rows[] = ['id' => (string) Str::uuid(), 'iso2' => $country['iso2'], 'name' => $country['name']];
            }
        }

        if ($rows !== []) {
            AddressCountry::query()->insert($rows);
        }

        foreach ([new CanadaGeographyProvider, new MalaysiaGeographyProvider, new PortugalGeographyProvider, new UnitedStatesGeographyProvider] as $provider) {
            $country = self::country($provider->countryCode());
            $existing = State::query()->where('country_id', $country->id)->pluck('code')->all();
            $states = [];

            foreach ($provider->stateSeedData()->states as $state) {
                if (! in_array($state['code'], $existing, true)) {
                    $states[] = ['id' => (string) Str::uuid(), 'country_id' => $country->id, 'country_code' => $country->iso2, 'name' => $state['name'], 'code' => $state['code']];
                }
            }

            if ($states !== []) {
                State::query()->insert($states);
            }
        }

        self::$regionalStates ??= array_values(array_filter(
            json_decode((string) file_get_contents(__DIR__ . '/../../../packages/addressing/resources/data/states.json'), true, flags: JSON_THROW_ON_ERROR),
            static fn (array $state): bool => in_array($state['country_code'], ['PK', 'TZ', 'BQ', 'IN'], true),
        ));
        foreach (['PK', 'TZ', 'BQ', 'IN'] as $code) {
            $country = self::country($code);
            $existing = State::query()->where('country_id', $country->id)->pluck('code')->all();
            $states = [];

            foreach (self::$regionalStates as $state) {
                if ($state['country_code'] === $code && ! in_array($state['state_code'], $existing, true)) {
                    $states[] = ['id' => (string) Str::uuid(), 'country_id' => $country->id, 'country_code' => $code, 'name' => $state['name'], 'code' => $state['state_code']];
                }
            }

            if ($states !== []) {
                State::query()->insert($states);
            }
        }

        $sourceIds = [
            'my:state:wilayah-persekutuan-labuan',
            'my:district:kedah:langkawi',
            'my:subdistrict:district:pahang:rompin:tioman',
            'my:subdistrict:district:pahang:rompin:bandar-tioman',
            'my:subdistrict:district:pahang:rompin:pekan-tioman',
            'my:subdistrict:district:perak:manjung:pangkor',
        ];
        $country = self::country('MY');

        $malaysiaAreas ??= (new MalaysiaGeographyProvider)->addressAreaSource()->areas()
            ->filter(static fn (AddressAreaData $area): bool => in_array($area->sourceId, $sourceIds, true))
            ->all();

        foreach ($malaysiaAreas as $area) {
            $record = AddressArea::query()->firstOrCreate(['source' => $area->source, 'source_id' => $area->sourceId], [
                'country_id' => $country->id,
                'country_code' => $country->iso2,
                'type' => $area->type,
                'level' => $area->level,
                'name' => $area->name,
                'code' => $area->code,
                'slug' => Str::slug($area->name),
                'is_active' => true,
            ]);

            if ($area->sourceId === 'my:state:wilayah-persekutuan-labuan') {
                AddressAreaStateLink::query()->firstOrCreate(['address_area_id' => $record->id, 'state_id' => self::state('MY', '15')->id, 'hierarchy_type' => 'administrative']);
            }
        }
    }

    public static function country(string $code): AddressCountry
    {
        return AddressCountry::query()->where('iso2', $code)->firstOrFail();
    }

    public static function state(string $country, string $code): State
    {
        return State::query()->where('country_id', self::country($country)->id)->where('code', $code)->firstOrFail();
    }
}
