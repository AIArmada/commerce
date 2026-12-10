<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Api;

interface GeographyAdminApi
{
    /** @return class-string */
    public function countryModelClass(): string;

    /** @return class-string */
    public function stateModelClass(): string;

    /** @return class-string */
    public function cityModelClass(): string;

    /** @return class-string */
    public function areaModelClass(): string;

    /** @return class-string */
    public function areaRoleModelClass(): string;

    /** @return class-string */
    public function areaNameModelClass(): string;

    /** @return class-string */
    public function areaRelationshipModelClass(): string;

    /** @return class-string */
    public function areaStateLinkModelClass(): string;

    /** @return array<string, string> */
    public function parentOptions(?string $countryId, ?string $currentAreaId = null): array;

    public function validateParentAssignment(string $areaId, string $parentId): ?string;

    public function validateParentCompatibility(?int $parentLevel, ?int $childLevel): ?string;

    public function currentHierarchyType(string $areaId): ?string;

    public function containedHierarchyType(string $areaId, string $source): ?string;

    public function areaLevel(string $areaId): ?int;

    public function childAreaCount(string $areaId): int;

    public function countryIso2(string $countryId): ?string;

    public function countryHasStates(string $countryCode): bool;

    public function stateBelongsToCountry(string $stateId, string $countryCode): bool;

    public function cityBelongsToCountryAndState(string $cityId, string $countryCode, ?string $stateId): bool;

    /** @param list<string> $areaIds */
    public function areasBelongToCountry(array $areaIds, string $countryCode): bool;

    /** @return array<string, string> */
    public function countryCodeOptions(): array;

    /** @return array<string, string> */
    public function countryIdOptions(): array;

    /** @return array<string, string> */
    public function countryCodeSelectOptions(): array;

    /** @return array<string, string> */
    public function countryRegions(): array;

    /** @return array<string, string> */
    public function areaTypes(): array;

    /** @return array<string, string> */
    public function areaLevels(): array;

    /** @return array<string, string> */
    public function areaSources(): array;

    /** @return array<string, string> */
    public function areaRoles(): array;

    /** @return array<string, string> */
    public function searchCities(string $countryCode, ?string $stateId, string $search): array;

    public function cityOptionLabel(string $cityId, string $countryCode, ?string $stateId): ?string;

    /**
     * @param  list<string>  $areaTypes
     * @param  list<int>  $areaLevels
     * @return array<string, string>
     */
    public function searchAssignmentAreas(string $countryCode, array $areaTypes, array $areaLevels, ?string $parentId, ?string $hierarchyType, string $search): array;

    /**
     * @param  list<string>  $areaTypes
     * @param  list<int>  $areaLevels
     */
    public function areaExistsUnderAncestor(string $parentId, ?string $hierarchyType, array $areaTypes, array $areaLevels): bool;

    /**
     * @param  list<string>  $areaTypes
     * @param  list<int>  $areaLevels
     * @param  list<string>  $ancestorTypes
     * @param  list<int>  $ancestorLevels
     */
    public function hasStructuralAreaLink(string $stateAreaId, ?string $hierarchyType, array $areaTypes, array $areaLevels, ?string $ancestorHierarchyType, array $ancestorTypes, array $ancestorLevels): bool;

    /**
     * @param  list<string>  $areaTypes
     * @param  list<int>  $areaLevels
     * @return list<string>
     */
    public function distinctAreaTypesUnderAncestor(string $parentId, ?string $hierarchyType, array $areaTypes, array $areaLevels): array;

    public function areaName(string $areaId): ?string;

    /** @return array<string, string> */
    public function searchActiveAreas(string $countryCode, string $search): array;

    public function activeAreaName(string $areaId, string $countryCode): ?string;
}
