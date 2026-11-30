<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Addressing\Features\Geography\Api\AreaReferenceReader;
use AIArmada\Addressing\Support\ModelResolver;
use InvalidArgumentException;

final readonly class ResolvePresetGeography
{
    public function __construct(
        private AddressGeographyResolver $geography,
        private AreaReferenceReader $references,
    ) {}

    /**
     * @param  array{country_code: string, state_code?: string, area_references?: list<array{source: string, source_id: string}>}  $definition
     * @return array{country_id: string, state_id: ?string, area_ids: list<string>}
     */
    public function execute(array $definition): array
    {
        $resolved = $this->geography->resolve(new AddressData(countryCode: $definition['country_code'], state: $definition['state_code'] ?? null));
        $ids = [];

        foreach ($definition['area_references'] ?? [] as $reference) {
            $id = $this->references->areaIdForSource($resolved->countryCode, $reference['source'], $reference['source_id']);

            if ($id === null) {
                throw new InvalidArgumentException('Seed the required addressing geography before installing the tax preset: ' . $reference['source_id']);
            }

            $exists = ModelResolver::areaClass()::query()
                ->whereKey($id)
                ->where('country_id', $resolved->countryId)
                ->where('is_active', true)
                ->exists();

            if (! $exists) {
                throw new InvalidArgumentException('Seed the required addressing geography before installing the tax preset: ' . $reference['source_id']);
            }

            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return ['country_id' => $resolved->countryId, 'state_id' => $resolved->stateId, 'area_ids' => $ids];
    }
}
