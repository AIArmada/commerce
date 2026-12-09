<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Schemas;

use AIArmada\Addressing\Contracts\CountryAddressProfile;
use AIArmada\Addressing\Data\AddressHierarchyDefinition;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Rules\ValidPostalCode;
use AIArmada\Addressing\Support\CountryAddressProfileResolver;
use AIArmada\FilamentAddressing\Rules\AddressAreasBelongToCountry;
use AIArmada\FilamentAddressing\Rules\CityBelongsToCountryAndState;
use AIArmada\FilamentAddressing\Rules\StateBelongsToCountry;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

class AddressFormSchema
{
    /** @return list<Select|TextInput> */
    public static function make(string $prefix = '', ?Model $record = null): array
    {
        $fields = [];
        $assignmentValues = $record !== null ? app(AddressAdminApi::class)->assignmentIdsByRole((string) $record->getKey()) : [];
        $assignmentRoles = self::assignmentRoles();

        $fields[] = Select::make($prefix . 'country_code')
            ->label('Country')
            ->options(app(GeographyAdminApi::class)->countryCodeSelectOptions())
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

        $fields[] = Select::make($prefix . 'city_id')
            ->label('Canonical city')
            ->getSearchResultsUsing(function (string $search, callable $get) use ($prefix): array {
                $countryCode = self::nullableString($get($prefix . 'country_code'));

                if ($countryCode === null) {
                    return [];
                }

                return app(GeographyAdminApi::class)->searchCities($countryCode, self::nullableString($get($prefix . 'state_id')), $search);
            })
            ->getOptionLabelUsing(function (mixed $value, callable $get) use ($prefix): ?string {
                if (! is_string($value)) {
                    return null;
                }

                return app(GeographyAdminApi::class)->cityOptionLabel($value, (string) $get($prefix . 'country_code'), self::nullableString($get($prefix . 'state_id')));
            })
            ->searchable()
            ->rules(fn (callable $get): array => [new CityBelongsToCountryAndState(
                self::nullableString($get($prefix . 'country_code')),
                self::nullableString($get($prefix . 'state_id')),
            )])
            ->visible(fn (callable $get): bool => self::nullableString($get($prefix . 'country_code')) !== null)
            ->live();

        foreach ($assignmentRoles as $role) {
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
                ->getSearchResultsUsing(function (string $search, callable $get) use ($prefix, $role): array {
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

                    $areaIds = self::areaIdsByRole($get, $prefix, $definition['hierarchy']);
                    $geography = app(GeographyAdminApi::class);

                    $parentId = $resolver->parentAreaIdForRole(
                        $countryCode,
                        $role,
                        self::nullableString($get($prefix . 'state_id')),
                        $areaIds,
                        static fn (string $probeRole, string $probeParentId): bool => $geography->areaExistsUnderAncestor($probeParentId, $hierarchyType, $areaTypes, $areaLevels),
                    );

                    if ($definition['level']->parentKey !== null && $parentId === null) {
                        return [];
                    }

                    return $geography->searchAssignmentAreas($countryCode, $areaTypes, $areaLevels, $parentId, $hierarchyType, $search);
                })
                ->getOptionLabelUsing(fn (mixed $value): ?string => $value === null ? null : app(GeographyAdminApi::class)->areaName((string) $value))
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

        return app(GeographyAdminApi::class)->countryHasStates($countryCode);
    }
}
