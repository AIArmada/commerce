<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Contracts\CountryDatasetSeeder;
use AIArmada\Addressing\Support\ModelResolver;
use RuntimeException;

final readonly class SeedAddressCountriesAction implements CountryDatasetSeeder
{
    /**
     * @param  (callable(string, int, int, string|null=): void)|null  $progress
     */
    public function execute(?callable $progress = null): array
    {
        return ModelResolver::countryClass()::query()->getConnection()->transaction(fn (): array => $this->seed($progress));
    }

    /**
     * @param  (callable(string, int, int, string|null=): void)|null  $progress
     * @return array{created: int, updated: int, skipped: int}
     */
    private function seed(?callable $progress): array
    {
        $path = __DIR__ . '/../../../../resources/data/countries.json';

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Country data file could not be read.');
        }

        $raw = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($raw)) {
            throw new RuntimeException('Country data file must contain a JSON array.');
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $total = count($raw);

        // One query replaces a SELECT per row.
        $countryClass = ModelResolver::countryClass();
        $existingByIso2 = $countryClass::query()->lockForUpdate()->get()->keyBy('iso2');

        foreach ($raw as $index => $row) {
            if ($progress !== null) {
                $progress('countries', $index + 1, $total);
            }

            if (! isset($row['iso2'], $row['name'])) {
                $skipped++;

                continue;
            }

            $translations = $row['translations'] ?? null;

            if (is_array($translations)) {
                ksort($translations);
            }

            $attrs = [
                'iso2' => $row['iso2'],
                'name' => $row['name'],
                'phone_code' => $row['phone_code'] ?? null,
                'iso3' => $row['iso3'] ?? null,
                'numeric_code' => $row['numeric_code'] ?? null,
                'native' => $row['native'] ?? null,
                'capital' => $row['capital'] ?? null,
                'region' => $row['region'] ?? null,
                'subregion' => $row['subregion'] ?? null,
                'tld' => $row['tld'] ?? null,
                'latitude' => is_numeric($row['latitude'] ?? null) ? round((float) $row['latitude'], 7) : null,
                'longitude' => is_numeric($row['longitude'] ?? null) ? round((float) $row['longitude'], 7) : null,
                'emoji' => $row['emoji'] ?? null,
                'emojiU' => $row['emojiU'] ?? null,
                'translations' => $translations,
            ];

            $existing = $existingByIso2->get($row['iso2']);

            if ($existing === null) {
                $country = new $countryClass;
                $country->fill($attrs);

                if (! $country->save()) {
                    $skipped++;

                    continue;
                }

                $existingByIso2->put($row['iso2'], $country);
                $created++;

                continue;
            }

            // jsonb reorders keys so order-only diffs must not count as
            // updates: compare key-sorted copies on both sides.
            $existingTranslations = $existing->translations;

            if (is_array($existingTranslations)) {
                ksort($existingTranslations);
            }

            if (is_array($attrs['translations']) && $existingTranslations === $attrs['translations']) {
                $attrs['translations'] = $existing->translations;
            }

            $existing->fill($attrs);

            if ($existing->isDirty()) {
                $existing->save();
                $updated++;
            } else {
                $skipped++;
            }
        }

        if ($progress !== null && $total === 0) {
            $progress('countries', 0, 0);
        }

        return compact('created', 'updated', 'skipped');
    }
}
