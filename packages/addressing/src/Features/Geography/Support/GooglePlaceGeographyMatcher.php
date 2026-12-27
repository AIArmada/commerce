<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Support;

use AIArmada\Addressing\Data\GooglePlaceAddressComponents;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Support\ModelResolver;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Grammar;
use Illuminate\Support\Str;

final class GooglePlaceGeographyMatcher
{
    public function resolveCountry(GooglePlaceAddressComponents $components): ?AddressCountry
    {
        $countryComponent = $components->component(['country']);

        if (! is_array($countryComponent)) {
            return null;
        }

        $shortCode = $this->stringValue($countryComponent['shortText'] ?? null);

        if (is_string($shortCode) && mb_strlen($shortCode) === 2) {
            $country = ModelResolver::countryClass()::query()
                ->where('iso2', Str::upper($shortCode))
                ->first();

            if ($country instanceof AddressCountry) {
                return $country;
            }
        }

        $countryName = $this->firstFilled([
            $countryComponent['longText'] ?? null,
            $countryComponent['shortText'] ?? null,
        ]);

        if (! filled($countryName)) {
            return null;
        }

        /** @var Collection<int, AddressCountry> $matches */
        $matches = ModelResolver::countryClass()::query()
            ->get()
            ->filter(fn (AddressCountry $country): bool => $this->normalizeLocationName((string) $country->name) === $this->normalizeLocationName($countryName))
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function resolveCountryCode(?AddressCountry $country, ?string $countryId): ?string
    {
        $iso2 = $country instanceof AddressCountry ? $country->iso2 : null;

        if (is_string($iso2) && $iso2 !== '') {
            return mb_strtoupper($iso2);
        }

        if ($countryId === null) {
            return null;
        }

        $stored = ModelResolver::countryClass()::query()->whereKey($countryId)->value('iso2');

        return is_string($stored) && $stored !== '' ? mb_strtoupper($stored) : null;
    }

    /**
     * @param  list<string>|null  $types
     * @param  list<int>|null  $levels
     */
    public function resolveArea(
        ?string $name,
        ?string $countryId,
        ?string $parentId,
        ?array $types,
        ?array $levels = null,
        ?string $countryCode = null,
    ): ?AddressArea {
        if (! filled($name)) {
            return null;
        }

        $normalized = $this->normalizeLocationName($name, $countryCode);
        $scopedQuery = $this->scopedAreaQuery($countryId, $parentId, $types, $levels);
        $matches = (clone $scopedQuery)
            ->whereRaw($this->raw($this->normalizedNameSql($scopedQuery, $countryCode) . ' = ?'), [$normalized])
            ->limit(2)
            ->get();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        if ($matches->count() !== 0 || $normalized === '') {
            return null;
        }

        $aliasQuery = ModelResolver::areaNameClass()::query();
        $matched = $aliasQuery
            ->whereRaw($this->raw($this->normalizedNameSql($aliasQuery, $countryCode) . ' = ?'), [$normalized])
            ->whereIn('address_area_id', (clone $scopedQuery)->select('id'))
            ->distinct()
            ->pluck('address_area_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($matched->count() !== 1) {
            return null;
        }

        $area = (clone $scopedQuery)->whereKey($matched->first())->first();

        return $area instanceof AddressArea ? $area : null;
    }

    /**
     * @param  list<string>  $types
     * @param  list<int>  $levels
     */
    public function resolveAreaFromPlaceName(
        ?string $placeName,
        ?string $countryId,
        string $parentId,
        ?string $countryCode,
        array $types,
        array $levels,
    ): ?AddressArea {
        if ($countryId === null || ! filled($placeName)) {
            return null;
        }

        $placeNeedle = $this->normalizeLocationName($placeName, $countryCode);

        if ($placeNeedle === '') {
            return null;
        }

        $placeNeedle = ' ' . $placeNeedle . ' ';
        $scopedQuery = $this->scopedAreaQuery(
            $countryId,
            $parentId,
            $types,
            $levels !== [] ? $levels : null,
        );
        $nameExpression = $this->normalizedNameSql(clone $scopedQuery, $countryCode);
        $nameMatches = (clone $scopedQuery)
            ->whereRaw($this->raw("{$nameExpression} <> '' AND STRPOS(?, ' ' || {$nameExpression} || ' ') > 0"), [$placeNeedle])
            ->pluck('id');
        $aliasQuery = ModelResolver::areaNameClass()::query();
        $aliasExpression = $this->normalizedNameSql($aliasQuery, $countryCode);
        $aliasMatches = $aliasQuery
            ->whereRaw($this->raw("{$aliasExpression} <> '' AND STRPOS(?, ' ' || {$aliasExpression} || ' ') > 0"), [$placeNeedle])
            ->whereIn('address_area_id', (clone $scopedQuery)->select('id'))
            ->distinct()
            ->pluck('address_area_id');
        $matchedIds = collect($nameMatches->all())
            ->merge($aliasMatches->all())
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($matchedIds->count() !== 1) {
            return null;
        }

        $area = (clone $scopedQuery)->whereKey($matchedIds->first())->first();

        return $area instanceof AddressArea ? $area : null;
    }

    /**
     * @param  list<string>|null  $types
     * @param  list<int>|null  $levels
     * @return Builder<AddressArea>
     */
    public function scopedAreaQuery(?string $countryId, ?string $parentId, ?array $types, ?array $levels): Builder
    {
        $query = ModelResolver::areaClass()::query()->where('is_active', true);

        if ($countryId !== null) {
            $query->where('country_id', $countryId);
        }

        if ($parentId !== null) {
            $query->where('parent_id', $parentId);
        }

        if ($types !== null && $types !== []) {
            $query->whereIn('type', $types);
        }

        if ($levels !== null && $levels !== []) {
            $query->whereIn('level', $levels);
        }

        return $query;
    }

    public function resolveStateId(?string $stateName, ?string $countryId, ?AddressArea $areaTreeRoot, ?string $countryCode = null): ?string
    {
        if ($areaTreeRoot instanceof AddressArea) {
            $bridged = AddressAreaStateBridge::stateIdForArea($areaTreeRoot);

            if ($bridged !== null) {
                return $bridged;
            }
        }

        if (! filled($stateName) || $countryId === null) {
            return null;
        }

        $normalized = $this->normalizeLocationName($stateName, $countryCode);
        $query = ModelResolver::stateClass()::query()->where('country_id', $countryId);
        $matches = $query
            ->whereRaw($this->raw($this->normalizedNameSql($query, $countryCode) . ' = ?'), [$normalized])
            ->limit(2)
            ->get();

        $match = $matches->first();

        return $matches->count() === 1 && $match !== null ? (string) $match->getKey() : null;
    }

    public function resolveCityId(?string $cityName, ?string $stateId, ?string $countryId, ?string $countryCode = null): ?string
    {
        if (! filled($cityName)) {
            return null;
        }

        $normalized = $this->normalizeLocationName($cityName, $countryCode);
        $query = ModelResolver::cityClass()::query();

        if ($stateId !== null) {
            $query->where('state_id', $stateId);
        } elseif ($countryId !== null) {
            $query->where('country_id', $countryId);
        } else {
            return null;
        }

        $matches = $query
            ->whereRaw($this->raw($this->normalizedNameSql($query, $countryCode) . ' = ?'), [$normalized])
            ->limit(2)
            ->get();

        $match = $matches->first();

        return $matches->count() === 1 && $match !== null ? (string) $match->getKey() : null;
    }

    private function raw(string $sql): Expression
    {
        return new class($sql) implements Expression
        {
            public function __construct(private readonly string $sql) {}

            public function getValue(Grammar $grammar): string
            {
                return $this->sql;
            }
        };
    }

    private function normalizedNameSql(Builder $query, ?string $countryCode, string $column = 'name'): string
    {
        $qualified = $query->getModel()->getConnection()->getQueryGrammar()->wrap($query->getModel()->qualifyColumn($column));
        $expression = "LOWER({$qualified})";
        $prefixes = $countryCode !== null ? GooglePlaceComponentMapper::namePrefixesToStrip($countryCode) : [];

        if ($prefixes !== []) {
            $alternation = implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), $prefixes));
            $expression = "REGEXP_REPLACE({$expression}, '^(?:{$alternation})\\y\\s*', '', 'g')";
        }

        $expression = "REGEXP_REPLACE({$expression}, '\\m(?:district|daerah)\\M', ' ', 'gi')";
        $expression = "REGEXP_REPLACE({$expression}, '[^[:alnum:]]+', ' ', 'g')";

        return "BTRIM(REGEXP_REPLACE({$expression}, '[[:space:]]+', ' ', 'g'))";
    }

    public function normalizeLocationName(?string $value, ?string $countryCode = null): string
    {
        if (! is_string($value)) {
            return '';
        }

        $text = Str::lower($value);

        if ($countryCode !== null) {
            $text = $this->stripCountryPrefixes($text, $countryCode);
        }

        return (string) Str::of($text)
            ->replaceMatches('/\b(?:district|daerah)\b/u', ' ')
            ->replaceMatches('/[^\pL\pN]+/u', ' ')
            ->squish();
    }

    private function stripCountryPrefixes(string $lowered, string $countryCode): string
    {
        $prefixes = GooglePlaceComponentMapper::namePrefixesToStrip($countryCode);

        if ($prefixes === []) {
            return $lowered;
        }

        $alternation = implode('|', array_map(
            static fn (string $prefix): string => preg_quote($prefix, '/'),
            $prefixes,
        ));

        $text = mb_ltrim($lowered);

        while (preg_match("/^(?:{$alternation})\\b\\s*/u", $text, $match) === 1) {
            if (! isset($match[0]) || $match[0] === '') {
                break;
            }

            $text = mb_substr($text, mb_strlen($match[0]));
        }

        return $text;
    }

    /**
     * @param  list<?string>  $values
     */
    private function firstFilled(array $values): ?string
    {
        foreach ($values as $value) {
            $value = $this->stringValue($value);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function stringValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }
}
