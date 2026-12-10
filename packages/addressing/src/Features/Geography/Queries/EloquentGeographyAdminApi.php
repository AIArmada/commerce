<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Queries;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaName;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRole;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaHierarchy;
use AIArmada\CommerceSupport\Support\LikeSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class EloquentGeographyAdminApi implements GeographyAdminApi
{
    /** @return class-string<Model> */
    public function countryModelClass(): string
    {
        return AddressCountry::class;
    }

    /** @return class-string<Model> */
    public function stateModelClass(): string
    {
        return State::class;
    }

    /** @return class-string<Model> */
    public function cityModelClass(): string
    {
        return City::class;
    }

    /** @return class-string<Model> */
    public function areaModelClass(): string
    {
        return AddressArea::class;
    }

    /** @return class-string<Model> */
    public function areaRoleModelClass(): string
    {
        return AddressAreaRole::class;
    }

    /** @return class-string<Model> */
    public function areaNameModelClass(): string
    {
        return AddressAreaName::class;
    }

    /** @return class-string<Model> */
    public function areaRelationshipModelClass(): string
    {
        return AddressAreaRelationship::class;
    }

    /** @return class-string<Model> */
    public function areaStateLinkModelClass(): string
    {
        return AddressAreaStateLink::class;
    }

    public function parentOptions(?string $countryId, ?string $currentAreaId = null): array
    {
        return AddressAreaHierarchy::parentOptions($countryId, $currentAreaId);
    }

    public function validateParentAssignment(string $areaId, string $parentId): ?string
    {
        $record = AddressArea::query()->find($areaId);
        $parent = AddressArea::query()->find($parentId);

        if ($record === null || $parent === null) {
            return null;
        }

        return AddressAreaHierarchy::validateParentAssignment($record, $parent);
    }

    public function validateParentCompatibility(?int $parentLevel, ?int $childLevel): ?string
    {
        return AddressAreaHierarchy::validateParentCompatibility($parentLevel, $childLevel);
    }

    public function currentHierarchyType(string $areaId): ?string
    {
        $hierarchyTypes = AddressAreaRelationship::query()
            ->where('child_address_area_id', $areaId)
            ->where('relationship_type', 'contains')
            ->pluck('hierarchy_type')
            ->filter(static fn (mixed $hierarchyType): bool => is_string($hierarchyType) && mb_trim($hierarchyType) !== '')
            ->unique()
            ->values();

        return $hierarchyTypes->count() === 1 && is_string($hierarchyTypes->first()) ? $hierarchyTypes->first() : null;
    }

    public function containedHierarchyType(string $areaId, string $source): ?string
    {
        $area = AddressArea::query()->find($areaId);

        if ($area === null) {
            return null;
        }

        $value = $area->ancestors()
            ->wherePivot('relationship_type', 'contains')
            ->wherePivot('source', $source)
            ->first()?->pivot?->getAttribute('hierarchy_type');

        return is_string($value) && mb_trim($value) !== '' ? $value : null;
    }

    public function areaLevel(string $areaId): ?int
    {
        $level = AddressArea::query()->whereKey($areaId)->value('level');

        return is_numeric($level) ? (int) $level : null;
    }

    public function childAreaCount(string $areaId): int
    {
        return AddressArea::query()->where('parent_id', $areaId)->count();
    }

    public function countryIso2(string $countryId): ?string
    {
        $country = AddressCountry::query()->find($countryId);

        if ($country === null || ! is_string($country->iso2)) {
            return null;
        }

        return $country->iso2;
    }

    public function countryHasStates(string $countryCode): bool
    {
        return State::query()
            ->whereHas('country', fn (Builder $query) => $query->where('iso2', mb_strtoupper($countryCode)))
            ->exists();
    }

    public function stateBelongsToCountry(string $stateId, string $countryCode): bool
    {
        return State::query()
            ->whereKey($stateId)
            ->whereHas('country', fn (Builder $query): Builder => $query->where('iso2', mb_strtoupper(mb_trim($countryCode))))
            ->exists();
    }

    public function cityBelongsToCountryAndState(string $cityId, string $countryCode, ?string $stateId): bool
    {
        return City::query()
            ->whereKey($cityId)
            ->whereHas('country', fn (Builder $query): Builder => $query->where('iso2', mb_strtoupper(mb_trim($countryCode))))
            ->where('state_id', $stateId)
            ->exists();
    }

    public function areasBelongToCountry(array $areaIds, string $countryCode): bool
    {
        if ($areaIds === []) {
            return true;
        }

        $count = AddressArea::query()
            ->where('country_code', mb_strtoupper(mb_trim($countryCode)))
            ->whereIn('id', $areaIds)
            ->count();

        return $count === count($areaIds);
    }

    public function countryCodeOptions(): array
    {
        return AddressCountry::query()
            ->orderBy('name')
            ->pluck('name', 'iso2')
            ->toArray();
    }

    public function countryIdOptions(): array
    {
        return AddressCountry::query()
            ->orderBy('name')
            ->get(['id', 'iso2', 'name'])
            ->mapWithKeys(fn (AddressCountry $c): array => [(string) $c->id => "{$c->iso2} — {$c->name}"])
            ->toArray();
    }

    public function countryCodeSelectOptions(): array
    {
        return AddressCountry::query()
            ->orderBy('name')
            ->get(['iso2', 'name'])
            ->mapWithKeys(fn (AddressCountry $country): array => [
                (string) $country->iso2 => "{$country->iso2} — {$country->name}",
            ])
            ->toArray();
    }

    public function countryRegions(): array
    {
        return AddressCountry::query()
            ->whereNotNull('region')
            ->distinct()
            ->orderBy('region')
            ->pluck('region', 'region')
            ->toArray();
    }

    public function areaTypes(): array
    {
        return AddressArea::query()
            ->distinct()
            ->orderBy('type')
            ->pluck('type', 'type')
            ->toArray();
    }

    public function areaLevels(): array
    {
        return AddressArea::query()
            ->whereNotNull('level')
            ->distinct()
            ->orderBy('level')
            ->pluck('level', 'level')
            ->map(static fn (mixed $level): string => (string) $level)
            ->toArray();
    }

    public function areaSources(): array
    {
        return AddressArea::query()
            ->distinct()
            ->orderBy('source')
            ->pluck('source', 'source')
            ->toArray();
    }

    public function areaRoles(): array
    {
        return AddressAreaRole::query()
            ->distinct()
            ->orderBy('role')
            ->pluck('role', 'role')
            ->mapWithKeys(static fn (string $role): array => [$role => str_replace('_', ' ', ucfirst($role))])
            ->all();
    }

    public function searchCities(string $countryCode, ?string $stateId, string $search): array
    {
        return City::query()
            ->whereHas('country', fn (Builder $query) => $query->where('iso2', mb_strtoupper($countryCode)))
            ->where('state_id', $stateId)
            ->where(fn (Builder $query) => LikeSearch::whereLike($query, 'name', LikeSearch::contains($search)))
            ->orderBy('name')
            ->limit(50)
            ->pluck('name', 'id')
            ->toArray();
    }

    public function cityOptionLabel(string $cityId, string $countryCode, ?string $stateId): ?string
    {
        $name = City::query()
            ->whereKey($cityId)
            ->whereHas('country', fn (Builder $query) => $query->where('iso2', mb_strtoupper($countryCode)))
            ->where('state_id', $stateId)
            ->value('name');

        return is_string($name) ? $name : null;
    }

    public function searchAssignmentAreas(string $countryCode, array $areaTypes, array $areaLevels, ?string $parentId, ?string $hierarchyType, string $search): array
    {
        $query = AddressArea::query()
            ->where('country_code', mb_strtoupper($countryCode))
            ->where('is_active', true)
            ->when($areaTypes !== [], fn (Builder $query): Builder => $query->whereIn('type', $areaTypes))
            ->when($areaLevels !== [], fn (Builder $query): Builder => $query->whereIn('level', $areaLevels));

        if ($parentId !== null) {
            $query->whereAncestorLink($parentId, $hierarchyType);
        }

        $needle = LikeSearch::contains($search);

        return $query
            ->where(function (Builder $searchQuery) use ($needle): void {
                LikeSearch::whereLike($searchQuery, 'name', $needle);
                LikeSearch::orWhereLike($searchQuery, 'slug', $needle);
                LikeSearch::orWhereLike($searchQuery, 'code', $needle);
            })
            ->orderBy('name')
            ->limit(50)
            ->pluck('name', 'id')
            ->toArray();
    }

    public function areaExistsUnderAncestor(string $parentId, ?string $hierarchyType, array $areaTypes, array $areaLevels): bool
    {
        return AddressArea::query()
            ->where('is_active', true)
            ->when($areaTypes !== [], fn (Builder $query): Builder => $query->whereIn('type', $areaTypes))
            ->when($areaLevels !== [], fn (Builder $query): Builder => $query->whereIn('level', $areaLevels))
            ->whereAncestorLink($parentId, $hierarchyType)
            ->exists();
    }

    public function hasStructuralAreaLink(string $stateAreaId, ?string $hierarchyType, array $areaTypes, array $areaLevels, ?string $ancestorHierarchyType, array $ancestorTypes, array $ancestorLevels): bool
    {
        $pivot = 'address_area_relationships';
        $query = AddressArea::query()
            ->where('is_active', true)
            ->when($areaTypes !== [], static fn (Builder $scoped): Builder => $scoped->whereIn('type', $areaTypes))
            ->when($areaLevels !== [], static fn (Builder $scoped): Builder => $scoped->whereIn('level', $areaLevels));

        $keyName = $query->getModel()->getQualifiedKeyName();

        return $query
            ->whereExists(function (QueryBuilder $exists) use ($pivot, $keyName, $hierarchyType, $stateAreaId, $ancestorTypes, $ancestorLevels, $ancestorHierarchyType): void {
                $exists->selectRaw('1')
                    ->from($pivot)
                    ->whereColumn($pivot . '.child_address_area_id', $keyName)
                    ->where($pivot . '.relationship_type', 'contains')
                    ->where($pivot . '.hierarchy_type', $hierarchyType)
                    ->whereIn($pivot . '.parent_address_area_id', AddressArea::query()
                        ->where('is_active', true)
                        ->when($ancestorTypes !== [], static fn (Builder $scoped): Builder => $scoped->whereIn('type', $ancestorTypes))
                        ->when($ancestorLevels !== [], static fn (Builder $scoped): Builder => $scoped->whereIn('level', $ancestorLevels))
                        ->whereAncestorLink($stateAreaId, $ancestorHierarchyType)
                        ->select('id'))
                    ->where(static function (QueryBuilder $valid) use ($pivot): void {
                        $valid->whereNull($pivot . '.valid_from')->orWhereDate($pivot . '.valid_from', '<=', CarbonImmutable::now());
                    })
                    ->where(static function (QueryBuilder $valid) use ($pivot): void {
                        $valid->whereNull($pivot . '.valid_until')->orWhereDate($pivot . '.valid_until', '>=', CarbonImmutable::now());
                    });
            })
            ->exists();
    }

    public function distinctAreaTypesUnderAncestor(string $parentId, ?string $hierarchyType, array $areaTypes, array $areaLevels): array
    {
        return array_values(AddressArea::query()
            ->where('is_active', true)
            ->when($areaTypes !== [], static fn (Builder $query): Builder => $query->whereIn('type', $areaTypes))
            ->when($areaLevels !== [], static fn (Builder $query): Builder => $query->whereIn('level', $areaLevels))
            ->whereAncestorLink($parentId, $hierarchyType)
            ->distinct()
            ->pluck('type')
            ->map(static fn (mixed $type): string => (string) $type)
            ->all());
    }

    public function areaName(string $areaId): ?string
    {
        $name = AddressArea::query()->whereKey($areaId)->value('name');

        return is_string($name) ? $name : null;
    }

    public function searchActiveAreas(string $countryCode, string $search): array
    {
        $query = AddressArea::query()
            ->where('country_code', mb_strtoupper(mb_trim($countryCode)))
            ->where('is_active', true);
        LikeSearch::whereLike($query, 'name', LikeSearch::contains(mb_trim($search)));

        return $query
            ->orderBy('name')
            ->orderBy('id')
            ->limit(50)
            ->pluck('name', 'id')
            ->all();
    }

    public function activeAreaName(string $areaId, string $countryCode): ?string
    {
        $name = AddressArea::query()
            ->whereKey($areaId)
            ->where('country_code', mb_strtoupper(mb_trim($countryCode)))
            ->value('name');

        return is_string($name) ? $name : null;
    }
}
