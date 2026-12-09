<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use InvalidArgumentException;

final readonly class ResolvePresetGeography
{
    /**
     * @param  array{country_code: string, state_code?: string, area_references?: list<array{source: string, source_id: string}>}  $definition
     * @return array{country_id: string, state_id: ?string, area_ids: list<string>}
     */
    public function execute(array $definition): array
    {
        return $this->executeMany(['zone' => $definition])['zone'];
    }

    /**
     * Presets contain canonical reference codes, not free-form addresses.
     * Resolve the immutable references in batches for this operation only.
     *
     * @param  array<string, array{country_code: string, state_code?: string, area_references?: list<array{source: string, source_id: string}>}>  $definitions
     * @return array<string, array{country_id: string, state_id: ?string, area_ids: list<string>}>
     */
    public function executeMany(array $definitions): array
    {
        if ($definitions === []) {
            return [];
        }

        $countries = AddressCountry::query()
            ->whereIn('iso2', array_unique(array_column($definitions, 'country_code')))
            ->get(['id', 'iso2'])
            ->keyBy('iso2');
        $stateCountries = [];
        $stateCodes = [];
        $references = [];

        foreach ($definitions as $definition) {
            $country = $countries->get($definition['country_code']);

            if ($country === null) {
                throw new InvalidArgumentException('Seed the required addressing country: ' . $definition['country_code']);
            }

            if (isset($definition['state_code'])) {
                $stateCountries[$country->id] = $country->id;
                $stateCodes[$definition['state_code']] = $definition['state_code'];
            }

            foreach ($definition['area_references'] ?? [] as $reference) {
                $references[$country->id][$reference['source']][] = $reference['source_id'];
            }
        }

        $states = [];

        if ($stateCodes !== []) {
            foreach (State::query()->whereIn('country_id', array_values($stateCountries))->whereIn('code', array_values($stateCodes))->get(['id', 'country_id', 'code']) as $state) {
                if ($state->code !== null) {
                    $states[$state->country_id][$state->code][] = $state->id;
                }
            }
        }

        $areas = [];

        foreach ($references as $countryId => $sources) {
            foreach ($sources as $source => $sourceIds) {
                foreach (AddressArea::query()
                    ->where('country_id', $countryId)
                    ->where('source', $source)
                    ->whereIn('source_id', array_unique($sourceIds))
                    ->where('is_active', true)
                    ->get(['id', 'source_id']) as $area) {
                    $areas[$countryId][$source][$area->source_id][] = $area->id;
                }
            }
        }

        $result = [];

        foreach ($definitions as $key => $definition) {
            $country = $countries->get($definition['country_code']);

            if ($country === null) {
                throw new InvalidArgumentException('Missing canonical country.');
            }

            $stateId = null;
            $ids = [];

            if (isset($definition['state_code'])) {
                $matches = $states[$country->id][$definition['state_code']] ?? [];

                if (count($matches) !== 1) {
                    throw new InvalidArgumentException('Seed the required unambiguous addressing state: ' . $definition['state_code']);
                }

                $stateId = $matches[0];
            }

            foreach ($definition['area_references'] ?? [] as $reference) {
                $matches = $areas[$country->id][$reference['source']][$reference['source_id']] ?? [];

                if (count($matches) !== 1) {
                    throw new InvalidArgumentException('Seed the required addressing geography before installing the tax preset: ' . $reference['source_id']);
                }

                $ids[] = $matches[0];
            }

            $ids = array_values(array_unique($ids));
            sort($ids);
            $result[$key] = ['country_id' => $country->id, 'state_id' => $stateId, 'area_ids' => $ids];
        }

        return $result;
    }
}
