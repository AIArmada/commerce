<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Actions;

use AIArmada\Addressing\Contracts\AddressAreaSearch;
use AIArmada\Addressing\Contracts\ResolutionGapReporter;
use AIArmada\Addressing\Data\AddressAreaMatchData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Queries\PostalCodeLookupKeys;
use AIArmada\CommerceSupport\Support\LikeSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class SearchAddressAreasAction implements AddressAreaSearch
{
    public function __construct(
        private PostalCodeLookupKeys $postalCodeLookupKeys,
        private ResolutionGapReporter $resolutionGapReporter,
    ) {}

    /**
     * @return list<AddressAreaMatchData>
     */
    public function execute(
        string $query,
        ?string $countryCode = null,
        ?string $role = null,
        ?string $type = null,
        ?string $parentId = null,
        ?string $hierarchyType = null,
        ?string $postalCode = null,
        int $limit = 25,
    ): array {
        $query = mb_trim($query);
        $limit = max(1, min(100, $limit));

        if ($query === '' || mb_strlen($query) > 255) {
            return [];
        }

        $countryCode = $countryCode === null ? null : mb_strtoupper(mb_trim($countryCode));
        $needle = mb_strtolower($query);
        $escapedNeedle = LikeSearch::escape($needle);
        $containsPattern = "%{$escapedNeedle}%";
        $prefixPattern = "{$escapedNeedle}%";

        if ($hierarchyType !== null && mb_trim($hierarchyType) === '') {
            return [];
        }

        $queryBuilder = AddressArea::query()
            ->where('is_active', true);

        if ($countryCode !== null) {
            $queryBuilder->where('country_code', $countryCode);
        }

        if ($type !== null) {
            $queryBuilder->where('type', $type);
        }

        if ($parentId !== null && $hierarchyType === null) {
            $queryBuilder->where('parent_id', $parentId);
        }

        if ($parentId !== null && $hierarchyType !== null) {
            $queryBuilder->whereAncestorLink($parentId, $hierarchyType);
        }

        if ($hierarchyType !== null && $parentId === null) {
            $queryBuilder->where(static function (Builder $hierarchyQuery) use ($hierarchyType): void {
                $hierarchyQuery
                    ->whereAncestorLink(null, $hierarchyType)
                    ->orWhere(static function (Builder $roots): void {
                        $roots->whereAncestorLinkMissing();
                    });
            });
        }

        if ($postalCode !== null) {
            $queryBuilder->whereHas('postalCodes', fn (Builder $codes): Builder => $codes->whereIn('code', $this->postalCodeLookupKeys->resolve($postalCode, $countryCode)));
        }

        if ($role !== null) {
            $queryBuilder->whereHas('roles', fn (Builder $roles): Builder => $roles->where('role', $role));
        }

        $results = $queryBuilder
            ->where(function (Builder $builder) use ($containsPattern, $needle): void {
                if (mb_strlen($needle) < 3) {
                    $builder
                        ->whereRaw('LOWER(name) = ?', [$needle])
                        ->orWhereRaw('LOWER(slug) = ?', [$needle])
                        ->orWhereHas('names', fn (Builder $names): Builder => $names->whereRaw('LOWER(name) = ?', [$needle]));

                    return;
                }

                $builder
                    ->where('name', 'ilike', $containsPattern)
                    ->orWhere('slug', 'ilike', $containsPattern)
                    ->orWhereHas('names', fn (Builder $names): Builder => $names->where('name', 'ilike', $containsPattern));
            })
            ->orderByRaw('CASE WHEN LOWER(name) = ? THEN 0 WHEN LOWER(name) LIKE ? ESCAPE \'\\\' THEN 1 ELSE 2 END', [$needle, $prefixPattern])
            ->orderBy('name')
            ->orderBy((new AddressArea)->getQualifiedKeyName())
            ->limit($limit)
            ->get(['id', 'country_id', 'country_code', 'parent_id', 'type', 'level', 'name', 'native_name', 'code', 'slug', 'source', 'source_id', 'latitude', 'longitude']);

        $this->logGapOnMiss($query, $countryCode, $role, $type, $parentId, $hierarchyType, $postalCode, $results);

        return array_values($results->map(static fn (AddressArea $area): AddressAreaMatchData => new AddressAreaMatchData(
            id: (string) $area->getKey(),
            countryId: $area->country_id,
            countryCode: $area->country_code,
            parentId: $area->parent_id,
            type: $area->type,
            level: $area->level,
            name: $area->name,
            nativeName: $area->native_name,
            code: $area->code,
            slug: $area->slug,
            source: $area->source,
            sourceId: $area->source_id,
            latitude: $area->latitude === null ? null : (float) $area->latitude,
            longitude: $area->longitude === null ? null : (float) $area->longitude,
        ))->all());
    }

    /**
     * @param  Collection<int, AddressArea>  $results
     */
    private function logGapOnMiss(
        string $query,
        ?string $countryCode,
        ?string $role,
        ?string $type,
        ?string $parentId,
        ?string $hierarchyType,
        ?string $postalCode,
        Collection $results,
    ): void {
        if ($results->isNotEmpty()) {
            return;
        }

        if ($countryCode === null || mb_strlen(mb_trim($countryCode)) !== 2) {
            return;
        }

        if (mb_strlen($query) < 3 || mb_strlen($query) > 255) {
            return;
        }

        if ($role !== null && (mb_trim($role) === '' || mb_strlen($role) > 50)) {
            return;
        }

        if ($type !== null || $parentId !== null || $hierarchyType !== null || $postalCode !== null) {
            return;
        }

        $this->resolutionGapReporter->report(
            'search',
            $countryCode,
            $role ?? 'area',
            $query,
        );
    }
}
