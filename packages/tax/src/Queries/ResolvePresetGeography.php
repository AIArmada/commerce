<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use InvalidArgumentException;

final readonly class ResolvePresetGeography
{
    public function __construct(private GeographyAdminApi $geography) {}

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

        $countryClass = ModelClassGuard::assertModelClass($this->geography->countryModelClass());
        $stateClass = ModelClassGuard::assertModelClass($this->geography->stateModelClass());
        $areaClass = ModelClassGuard::assertModelClass($this->geography->areaModelClass());

        $countries = [];

        foreach ($countryClass::query()
            ->whereIn('iso2', array_unique(array_column($definitions, 'country_code')))
            ->get(['id', 'iso2']) as $country) {
            $iso2 = $country->getAttribute('iso2');
            $id = $country->getAttribute('id');

            if (is_string($iso2) && is_string($id)) {
                $countries[$iso2] = $id;
            }
        }

        $stateCountries = [];
        $stateCodes = [];
        $references = [];

        foreach ($definitions as $definition) {
            $countryId = $countries[$definition['country_code']] ?? null;

            if ($countryId === null) {
                throw new InvalidArgumentException('Seed the required addressing country: ' . $definition['country_code']);
            }

            if (isset($definition['state_code'])) {
                $stateCountries[$countryId] = $countryId;
                $stateCodes[$definition['state_code']] = $definition['state_code'];
            }

            foreach ($definition['area_references'] ?? [] as $reference) {
                $references[$countryId][$reference['source']][] = $reference['source_id'];
            }
        }

        $states = [];

        if ($stateCodes !== []) {
            foreach ($stateClass::query()->whereIn('country_id', array_values($stateCountries))->whereIn('code', array_values($stateCodes))->get(['id', 'country_id', 'code']) as $state) {
                $code = $state->getAttribute('code');
                $stateCountryId = $state->getAttribute('country_id');
                $id = $state->getAttribute('id');

                if (is_string($code) && is_string($stateCountryId) && is_string($id)) {
                    $states[$stateCountryId][$code][] = $id;
                }
            }
        }

        $areas = [];

        foreach ($references as $countryId => $sources) {
            foreach ($sources as $source => $sourceIds) {
                foreach ($areaClass::query()
                    ->where('country_id', $countryId)
                    ->where('source', $source)
                    ->whereIn('source_id', array_unique($sourceIds))
                    ->where('is_active', true)
                    ->get(['id', 'source_id']) as $area) {
                    $sourceId = $area->getAttribute('source_id');
                    $id = $area->getAttribute('id');

                    if (is_string($sourceId) && is_string($id)) {
                        $areas[$countryId][$source][$sourceId][] = $id;
                    }
                }
            }
        }

        $result = [];

        foreach ($definitions as $key => $definition) {
            $countryId = $countries[$definition['country_code']] ?? null;

            if ($countryId === null) {
                throw new InvalidArgumentException('Missing canonical country.');
            }

            $stateId = null;
            $ids = [];

            if (isset($definition['state_code'])) {
                $matches = $states[$countryId][$definition['state_code']] ?? [];

                if (count($matches) !== 1) {
                    throw new InvalidArgumentException('Seed the required unambiguous addressing state: ' . $definition['state_code']);
                }

                $stateId = $matches[0];
            }

            foreach ($definition['area_references'] ?? [] as $reference) {
                $matches = $areas[$countryId][$reference['source']][$reference['source_id']] ?? [];

                if (count($matches) !== 1) {
                    throw new InvalidArgumentException('Seed the required addressing geography before installing the tax preset: ' . $reference['source_id']);
                }

                $ids[] = $matches[0];
            }

            $ids = array_values(array_unique($ids));
            sort($ids);
            $result[$key] = ['country_id' => $countryId, 'state_id' => $stateId, 'area_ids' => $ids];
        }

        return $result;
    }
}
