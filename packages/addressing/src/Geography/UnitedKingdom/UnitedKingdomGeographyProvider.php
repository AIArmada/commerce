<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Geography\UnitedKingdom;

use AIArmada\Addressing\Contracts\AddressAreaSource;
use AIArmada\Addressing\Contracts\CountryAddressAreaMetadataProvider;
use AIArmada\Addressing\Contracts\CountryAreaTypeLabelProvider;
use AIArmada\Addressing\Contracts\CountryGeographyProvider;
use AIArmada\Addressing\Contracts\CountryHierarchyProvider;
use AIArmada\Addressing\Contracts\CountryPostalCodeNormalizer;
use AIArmada\Addressing\Data\AddressHierarchyDefinition;
use AIArmada\Addressing\Data\AddressLevelDefinition;
use AIArmada\Addressing\Data\CountryStateSeedData;
use AIArmada\Addressing\Support\CsvAddressAreaSource;

class UnitedKingdomGeographyProvider implements CountryAddressAreaMetadataProvider, CountryAreaTypeLabelProvider, CountryGeographyProvider, CountryHierarchyProvider, CountryPostalCodeNormalizer
{
    public const string AREA_SOURCE = 'aiarmada_addressing_united_kingdom_v1';

    private const string PROVIDER_KEY = 'aiarmada.addressing.united_kingdom';

    public function providerKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function countryCode(): string
    {
        return 'GB';
    }

    /** @return list<string> */
    public function postalCodeLookupKeys(string $code): array
    {
        $code = mb_strtoupper(mb_trim($code));
        $compact = (string) preg_replace('/\s+/', '', $code);
        $keys = [$code];

        if ($compact !== $code) {
            $keys[] = $compact;
        }

        if (preg_match('/^([A-Z]{1,2}[0-9][A-Z0-9]?)([0-9][A-Z]{2})$/', $compact, $matches) === 1) {
            $keys[] = $matches[1] . ' ' . $matches[2];
            $keys[] = $matches[1];
        } elseif (preg_match('/^([A-Z]{1,2}[0-9][A-Z0-9]?)$/', $compact, $matches) === 1) {
            $keys[] = $matches[1];
        }

        return array_values(array_unique($keys));
    }

    public function stateSeedData(): CountryStateSeedData
    {
        return new CountryStateSeedData($this->stateDefinitions());
    }

    /** @return list<AddressHierarchyDefinition> */
    public function addressHierarchies(): array
    {
        return [
            new AddressHierarchyDefinition(
                key: 'administrative',
                label: 'Administrative / Territorial Geography',
                levels: [
                    new AddressLevelDefinition(
                        key: 'nation',
                        label: 'Nation',
                        kind: 'state',
                        hierarchyType: 'administrative',
                        areaTypes: ['nation'],
                        areaLevel: 1,
                    ),
                    new AddressLevelDefinition(
                        key: 'county',
                        label: 'County / Council area / County borough / District',
                        kind: 'area',
                        hierarchyType: 'administrative',
                        areaTypes: ['county', 'council_area', 'county_borough', 'district'],
                        areaLevels: [2],
                        parentKey: 'nation',
                        assignmentRole: 'county',
                    ),
                ],
            ),
        ];
    }

    /** @return array<string, string> */
    public function areaTypeLabels(): array
    {
        return [
            'nation' => 'Nation',
            'county' => 'County',
            'council_area' => 'Council Area',
            'county_borough' => 'County Borough',
            'district' => 'District',
        ];
    }

    /** @return list<array{state_code: string, type_labels: array<string, string>}> */
    public function stateAreaTypeLabels(): array
    {
        return [];
    }

    /** @return array<string, list<array{role: string, country_code?: string, is_primary?: bool}>> */
    public function areaRoles(): array
    {
        $roles = [];

        foreach ($this->addressAreaSource()->areas() as $area) {
            $areaRoles = match ($area->type) {
                'nation' => ['nation'],
                'county' => ['county'],
                'council_area' => ['county'],
                'county_borough' => ['county'],
                'district' => ['county'],
                default => [],
            };

            $roles[$area->sourceId] = array_map(
                static fn (string $role): array => ['role' => $role, 'country_code' => 'GB', 'is_primary' => true],
                $areaRoles,
            );
        }

        return $roles;
    }

    /** @return array<string, list<array{name: string, name_type?: string, is_preferred?: bool}>> */
    public function areaNames(): array
    {
        return [];
    }

    /** @return array<string, list<array{parent_source_id: string, relationship_type: string, hierarchy_type: string}>> */
    public function areaRelationships(): array
    {
        $relationships = [];

        foreach ($this->addressAreaSource()->areas() as $area) {
            if ($area->parentSourceId === null) {
                continue;
            }

            $relationships[$area->sourceId][] = [
                'parent_source_id' => $area->parentSourceId,
                'relationship_type' => 'contains',
                'hierarchy_type' => 'administrative',
            ];
        }

        return $relationships;
    }

    public function addressAreaSource(): AddressAreaSource
    {
        return new CsvAddressAreaSource(
            __DIR__ . '/../../../resources/geography/united-kingdom-address-areas.csv',
            self::AREA_SOURCE,
        );
    }

    /**
     * @return array<string, array{area_code: string, source: string, area_level: int, hierarchy_types?: list<string>}>
     */
    public function stateAreaMappings(): array
    {
        /** @var array<string, string> */
        $areaCodes = [
            'ENG' => 'ENG',
            'NIR' => 'NIR',
            'SCT' => 'SCT',
            'WLS' => 'WLS',
        ];

        return array_map(
            static fn (string $areaCode): array => [
                'area_code' => $areaCode,
                'source' => self::AREA_SOURCE,
                'area_level' => 1,
                'hierarchy_types' => ['administrative'],
            ],
            $areaCodes,
        );
    }

    /**
     * @return list<array{name: string, code: string}>
     */
    private function stateDefinitions(): array
    {
        return [
            ['name' => 'England', 'code' => 'ENG'],
            ['name' => 'Northern Ireland', 'code' => 'NIR'],
            ['name' => 'Scotland', 'code' => 'SCT'],
            ['name' => 'Wales', 'code' => 'WLS'],
        ];
    }
}
