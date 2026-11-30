<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Schemas;

use AIArmada\Addressing\Contracts\CountryAddressProfile;
use AIArmada\Addressing\Data\AddressHierarchyDefinition;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Rules\ValidPostalCode;
use AIArmada\Addressing\Support\CountryAddressProfileResolver;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\FilamentAddressing\Rules\AddressAreasBelongToCountry;
use AIArmada\FilamentAddressing\Rules\CityBelongsToCountryAndState;
use AIArmada\FilamentAddressing\Rules\StateBelongsToCountry;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

class AddressFormSchema
{
    /** @return list<Select|TextInput> */
    public static function make(string $prefix = '', ?Address $record = null): array
    {
        $fields = [];
        $assignmentValues = $record?->areaAssignments()->pluck('address_area_id', 'role')->toArray() ?? [];
        $assignmentRoles = self::assignmentRoles();

        $fields[] = Select::make($prefix . 'country_code')
            ->label('Country')
            ->options(
                config('filament-addressing.resources.countries.model', AddressCountry::class)::query()
                    ->orderBy('name')
                    ->get(['iso2', 'name'])
                    ->mapWithKeys(fn (AddressCountry $country): array => [
                        $country->iso2 => "{$country->iso2} — {$country->name}",
                    ])
                    ->toArray(),
            )
            ->searchable()
            ->required()
            ->live()
            ->afterStateUpdated(function (callable $set) use ($prefix): void {
                $set($prefix . 'state_id', null);
                $set($prefix . 'city_id', null);
                $set($prefix . 'area_assignments', []);
            });

        $fields[] = TextInput::make($prefix . 'label')
            ->label('Label')
            ->maxLength(255);

        $fields[] = TextInput::make($prefix . 'line1')
            ->label('Line 1')
            ->maxLength(255);

        $fields[] = TextInput::make($prefix . 'line2')
            ->label('Line 2')
            ->maxLength(255);

        $fields[] = TextInput::make($prefix . 'line3')
            ->label('Line 3')
            ->maxLength(255);

        $fields[] = TextInput::make($prefix . 'city')
            ->label('City / Locality (free text)')
            ->maxLength(255);

        $fields[] = Select::make($prefix . 'state_id')
            ->label(function (callable $get) use ($prefix): string {
                $level = app(CountryAddressProfileResolver::class)
                    ->stateLevel(self::nullableString($get($prefix . 'country_code')));

                return $level->label ?? 'State / Province';
            })
            ->options(function (callable $get) use ($prefix): array {
                $countryCode = self::nullableString($get($prefix . 'country_code'));

                if ($countryCode === null) {
                    return [];
                }

                // Core owns hierarchy truth: list only provider state-kind
                // roots so every option resolves to an area parent.
                // Provider-less countries fall back to all states.
                $query = app(CountryAddressProfileResolver::class)->stateOptionsQuery($countryCode);

                if ($query === null) {
                    return [];
                }

                return $query->pluck('name', 'id')->toArray();
            })
            ->searchable()
            ->rules(fn (callable $get): array => [new StateBelongsToCountry($get($prefix . 'country_code'))])
            ->visible(fn (callable $get): bool => self::countryHasStates($get($prefix . 'country_code')))
            ->afterStateUpdated(function (callable $set, callable $get) use ($prefix): void {
                $set($prefix . 'city_id', null);
                foreach (app(CountryAddressProfileResolver::class)->stateDependentRoles(self::nullableString($get($prefix . 'country_code'))) as $role) {
                    $set($prefix . 'area_assignments.' . $role, null);
                }
            })
            ->live();

        $cityClass = config('filament-addressing.resources.cities.model', City::class);
        $fields[] = Select::make($prefix . 'city_id')
            ->label('Canonical city')
            ->getSearchResultsUsing(function (string $search, callable $get) use ($prefix, $cityClass): array {
                $countryCode = self::nullableString($get($prefix . 'country_code'));

                if ($countryCode === null) {
                    return [];
                }

                $needle = LikeSearch::contains($search);

                return $cityClass::query()
                    ->whereHas('country', fn ($query) => $query->where('iso2', mb_strtoupper($countryCode)))
                    ->where('state_id', self::nullableString($get($prefix . 'state_id')))
                    ->where(fn ($query) => LikeSearch::whereLike($query, 'name', $needle))
                    ->orderBy('name')
                    ->limit(50)
                    ->pluck('name', 'id')
                    ->toArray();
            })
            ->getOptionLabelUsing(function (mixed $value, callable $get) use ($prefix, $cityClass): ?string {
                if (! is_string($value)) {
                    return null;
                }

                return $cityClass::query()
                    ->whereKey($value)
                    ->whereHas('country', fn ($query) => $query->where('iso2', mb_strtoupper((string) $get($prefix . 'country_code'))))
                    ->where('state_id', self::nullableString($get($prefix . 'state_id')))
                    ->value('name');
            })
            ->searchable()
            ->rules(fn (callable $get): array => [new CityBelongsToCountryAndState(
                self::nullableString($get($prefix . 'country_code')),
                self::nullableString($get($prefix . 'state_id')),
            )])
            ->visible(fn (callable $get): bool => self::nullableString($get($prefix . 'country_code')) !== null)
            ->live();

        foreach ($assignmentRoles as $role) {
            $areaClass = config('filament-addressing.resources.areas.model', AddressArea::class);
            $field = $prefix . 'area_assignments.' . $role;

            $fields[] = Select::make($field)
                ->label(function (callable $get) use ($prefix, $role): string {
                    $countryCode = self::nullableString($get($prefix . 'country_code'));

                    if ($countryCode === null) {
                        return str_replace('_', ' ', ucfirst($role));
                    }

                    $resolver = app(CountryAddressProfileResolver::class);
                    $definition = $resolver->definitionForRole($countryCode, $role);

                    if ($definition === null) {
                        return str_replace('_', ' ', ucfirst($role));
                    }

                    return $resolver->levelLabel(
                        $countryCode,
                        $role,
                        self::nullableString($get($prefix . 'state_id')),
                        self::areaIdsByRole($get, $prefix, $definition['hierarchy']),
                    ) ?? str_replace('_', ' ', ucfirst($role));
                })
                ->getSearchResultsUsing(function (string $search, callable $get) use ($prefix, $areaClass, $role): array {
                    $countryCode = $get($prefix . 'country_code');

                    if (! is_string($countryCode) || mb_trim($countryCode) === '') {
                        return [];
                    }

                    $resolver = app(CountryAddressProfileResolver::class);
                    $definition = $resolver->definitionForRole($countryCode, $role);

                    if ($definition === null) {
                        return [];
                    }

                    $areaTypes = CountryAddressProfileResolver::areaTypesForLevel($definition['level']);
                    $areaLevels = CountryAddressProfileResolver::areaLevelsForLevel($definition['level']);
                    $hierarchyType = CountryAddressProfileResolver::hierarchyType($definition['hierarchy'], $definition['level']);

                    $query = $areaClass::query()
                        ->where('country_code', mb_strtoupper($countryCode))
                        ->where('is_active', true)
                        ->when($areaTypes !== [], fn ($query) => $query->whereIn('type', $areaTypes))
                        ->when($areaLevels !== [], fn ($query) => $query->whereIn('level', $areaLevels));

                    $areaIds = self::areaIdsByRole($get, $prefix, $definition['hierarchy']);

                    $parentId = $resolver->parentAreaIdForRole(
                        $countryCode,
                        $role,
                        self::nullableString($get($prefix . 'state_id')),
                        $areaIds,
                        static fn (string $probeRole, string $probeParentId): bool => $areaClass::query()
                            ->where('is_active', true)
                            ->when($areaTypes !== [], fn ($probe) => $probe->whereIn('type', $areaTypes))
                            ->when($areaLevels !== [], fn ($probe) => $probe->whereIn('level', $areaLevels))
                            ->whereAncestorLink($probeParentId, $hierarchyType)
                            ->exists(),
                    );

                    if ($definition['level']->parentKey !== null && $parentId === null) {
                        return [];
                    }

                    if ($parentId !== null) {
                        $query->whereAncestorLink($parentId, $hierarchyType);
                    }

                    $needle = LikeSearch::contains($search);

                    return $query
                        ->where(function ($searchQuery) use ($needle): void {
                            LikeSearch::whereLike($searchQuery, 'name', $needle);
                            LikeSearch::orWhereLike($searchQuery, 'slug', $needle);
                            LikeSearch::orWhereLike($searchQuery, 'code', $needle);
                        })
                        ->orderBy('name')
                        ->limit(50)
                        ->pluck('name', 'id')
                        ->toArray();
                })
                ->getOptionLabelUsing(fn (mixed $value): ?string => $value === null ? null : $areaClass::query()->whereKey($value)->value('name'))
                ->searchable()
                ->rules(fn (callable $get): array => [new AddressAreasBelongToCountry($get($prefix . 'country_code'))])
                ->default($assignmentValues[$role] ?? null)
                ->dehydrated(false)
                ->visible(fn (callable $get): bool => app(CountryAddressProfileResolver::class)->definitionForRole(self::nullableString($get($prefix . 'country_code')), $role) !== null)
                ->afterStateUpdated(function (callable $set, callable $get) use ($prefix, $role): void {
                    foreach (app(CountryAddressProfileResolver::class)->successorRoles(self::nullableString($get($prefix . 'country_code')), $role) as $childRole) {
                        $set($prefix . 'area_assignments.' . $childRole, null);
                    }
                })
                ->live();
        }

        $fields[] = TextInput::make($prefix . 'postcode')
            ->label('Postcode')
            ->maxLength(20)
            ->rules(fn (callable $get): array => [new ValidPostalCode((string) $get($prefix . 'country_code'))]);

        foreach (['latitude', 'longitude'] as $coordinate) {
            $fields[] = TextInput::make($prefix . $coordinate)
                ->numeric()
                ->minValue($coordinate === 'latitude' ? -90 : -180)
                ->maxValue($coordinate === 'latitude' ? 90 : 180)
                ->step(0.0000001);
        }

        foreach (['google_place_id', 'google_feature_id', 'google_cid', 'google_entity_id'] as $identifier) {
            $fields[] = TextInput::make($prefix . $identifier)->maxLength(255);
        }

        foreach (['google_maps_url', 'waze_url'] as $navigationUrl) {
            $fields[] = TextInput::make($prefix . $navigationUrl)
                ->url()
                ->maxLength(2048);
        }

        return $fields;
    }

    /**
     * Read area assignments from raw form state.
     *
     * Area selects are dehydrated(false), so consumers must read them via
     * `$form->getRawState()` and pass the result to
     * AddressAssignmentWriter after saving the address.
     *
     * @param  array<string, mixed>  $rawState
     * @return array<string, string|null>
     */
    public static function extractAreaAssignments(array $rawState, string $prefix = ''): array
    {
        $assignments = $rawState[$prefix . 'area_assignments'] ?? [];

        if (! is_array($assignments)) {
            return [];
        }

        $filtered = [];

        foreach ($assignments as $role => $areaId) {
            if (is_string($role) && ($areaId === null || is_string($areaId))) {
                $filtered[$role] = $areaId;
            }
        }

        return $filtered;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    private static function assignmentRoles(): array
    {
        $roles = [];

        foreach (config('addressing.geography.providers', []) as $providerClass) {
            if (! is_string($providerClass)) {
                continue;
            }

            $provider = app($providerClass);

            if (! $provider instanceof CountryAddressProfile) {
                continue;
            }

            foreach ($provider->addressHierarchies() as $hierarchy) {
                foreach ($hierarchy->levels as $level) {
                    if ($level->kind === 'state') {
                        continue;
                    }

                    $roles[] = CountryAddressProfileResolver::roleForLevel($hierarchy, $level);
                }
            }
        }

        return array_values(array_unique($roles));
    }

    /** @return array<string, ?string> */
    private static function areaIdsByRole(callable $get, string $prefix, AddressHierarchyDefinition $hierarchy): array
    {
        $areaIds = [];

        foreach ($hierarchy->levels as $level) {
            if ($level->kind === 'state') {
                continue;
            }

            $levelRole = CountryAddressProfileResolver::roleForLevel($hierarchy, $level);
            $areaIds[$levelRole] = self::nullableString($get($prefix . 'area_assignments.' . $levelRole));
        }

        return $areaIds;
    }

    private static function countryHasStates(mixed $countryCode): bool
    {
        $countryCode = self::nullableString($countryCode);

        if ($countryCode === null) {
            return false;
        }

        return ModelResolver::stateClass()::query()
            ->whereHas('country', fn ($query) => $query->where('iso2', mb_strtoupper($countryCode)))
            ->exists();
    }
}
