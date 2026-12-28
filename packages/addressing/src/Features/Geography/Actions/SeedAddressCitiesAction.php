<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Contracts\CityDatasetSeeder;
use AIArmada\Addressing\Support\CitySeedRowReader;
use AIArmada\Addressing\Support\ModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class SeedAddressCitiesAction implements CityDatasetSeeder
{
    private const array PUERTO_RICO_RETIRED_STATE_CODES = [
        'AR' => '013',
        'BY' => '021',
        'CG' => '025',
        'CL' => '031',
        'GN' => '061',
        'MG' => '097',
        'PO' => '113',
        'SJ' => '127',
        'TB' => '137',
        'TA' => '139',
    ];

    /**
     * @param  array<int, mixed>|null  $cities
     * @param  (callable(string, int, int, string=): void)|null  $progress
     * @return array{created: int, updated: int, skipped: int}
     */
    public function execute(?array $cities = null, ?callable $progress = null): array
    {
        return ModelResolver::cityClass()::query()->getConnection()->transaction(fn (): array => $this->seed($cities, $progress));
    }

    /**
     * @param  array<int, mixed>|null  $cities
     * @param  (callable(string, int, int, string=): void)|null  $progress
     * @return array{created: int, updated: int, skipped: int}
     */
    private function seed(?array $cities, ?callable $progress): array
    {
        $chunks = $cities === null
            ? (new CitySeedRowReader(__DIR__ . '/../../../../resources/data/cities.json'))->readAllChunks(2000)
            : array_chunk($cities, 2000);
        $total = $cities === null ? 0 : count($cities);

        $cityClass = ModelResolver::cityClass();
        $stateClass = ModelResolver::stateClass();

        $countryIds = ModelResolver::countryClass()::query()->pluck('id', 'iso2')->all();
        $stateIds = $stateClass::query()
            ->get(['id', 'country_id', 'code'])
            ->mapWithKeys(fn ($state) => [$state->country_id . '|' . $state->code => $state->id])
            ->all();

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $done = 0;
        $now = CarbonImmutable::now()->toDateTimeString();

        foreach ($chunks as $chunk) {
            $chunkCountryIds = [];

            foreach ($chunk as $row) {
                if (isset($row['country_code'], $countryIds[$row['country_code']])) {
                    $chunkCountryIds[] = $countryIds[$row['country_code']];
                }
            }

            $existingByKey = $cityClass::query()
                ->lockForUpdate()
                ->whereIn('country_id', array_values(array_unique($chunkCountryIds)))
                ->whereIn('name', array_column($chunk, 'name'))
                ->get(['id', 'country_id', 'state_id', 'name', 'country_code', 'state_code', 'latitude', 'longitude'])
                ->keyBy(function ($city) use ($stateIds): string {
                    $stateCode = $this->canonicalStateCode($city->country_code, $city->state_code);
                    $stateId = $stateCode !== null
                        ? ($stateIds[$city->country_id . '|' . $stateCode] ?? $city->state_id)
                        : $city->state_id;

                    return $city->country_id . '|' . ($stateId ?? '') . '|' . $city->name;
                });

            $inserts = [];

            foreach ($chunk as $row) {
                if (! isset($row['name'], $row['country_code'])) {
                    $skipped++;

                    continue;
                }

                $countryId = $countryIds[$row['country_code']] ?? null;

                if ($countryId === null) {
                    $skipped++;

                    continue;
                }

                $stateCode = $this->canonicalStateCode($row['country_code'] ?? null, $row['state_code'] ?? null);
                // upstream city/state datasets drift (518 cities reference
                // codes absent from states.json) — keep the code string, null the link.
                $stateId = $stateCode !== null
                    ? ($stateIds[$countryId . '|' . $stateCode] ?? null)
                    : null;

                $attrs = [
                    'country_id' => $countryId,
                    'state_id' => $stateId,
                    'name' => $row['name'],
                    'country_code' => $row['country_code'] ?? null,
                    'state_code' => $stateCode,
                    'latitude' => is_numeric($row['latitude'] ?? null) ? round((float) $row['latitude'], 7) : null,
                    'longitude' => is_numeric($row['longitude'] ?? null) ? round((float) $row['longitude'], 7) : null,
                ];

                $key = $countryId . '|' . ($stateId ?? '') . '|' . $row['name'];
                $existing = $existingByKey->get($key);

                if ($existing === null) {
                    if (isset($inserts[$key])) {
                        $skipped++;

                        continue;
                    }

                    $inserts[$key] = [
                        'id' => (string) Str::uuid7(),
                        ...$attrs,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $created++;

                    continue;
                }

                $existing->fill($attrs);

                if ($existing->isDirty()) {
                    $existing->save();
                    $updated++;
                } else {
                    $skipped++;
                }
            }

            if ($inserts !== []) {
                $cityClass::query()->insert(array_values($inserts));
            }

            $done += count($chunk);

            if ($progress !== null) {
                $progress('cities', $done, $total);
            }
        }

        if ($progress !== null && $total === 0) {
            $progress('cities', 0, 0);
        }

        return compact('created', 'updated', 'skipped');
    }

    private function canonicalStateCode(?string $countryCode, ?string $stateCode): ?string
    {
        if ($stateCode === null) {
            return null;
        }

        return mb_strtoupper((string) $countryCode) === 'PR'
            ? (self::PUERTO_RICO_RETIRED_STATE_CODES[mb_strtoupper($stateCode)] ?? $stateCode)
            : $stateCode;
    }
}
