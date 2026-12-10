<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxZoneResource\Schemas;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxZone;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

final class TaxZoneForm
{
    public static function configure(Schema $schema): Schema
    {
        $countryClass = ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->countryModelClass());
        $stateClass = ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->stateModelClass());
        $areaClass = ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass());

        return $schema
            ->schema([
                Group::make()
                    ->schema([
                        Section::make('Zone Details')
                            ->schema([
                                TextInput::make('name')
                                    ->label('Zone Name')
                                    ->required()
                                    ->maxLength(255),

                                TextInput::make('code')
                                    ->label('Code')
                                    ->required()
                                    ->maxLength(20)
                                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule): Unique {
                                        $config = OwnerScopeConfigFactory::forModelClass(TaxZone::class);

                                        if (! $config->enabled) {
                                            return $rule;
                                        }

                                        $owner = OwnerUiScope::resolveOwner(TaxZone::class);

                                        if ($owner !== null) {
                                            return $rule
                                                ->where($config->ownerTypeColumn, $owner->getMorphClass())
                                                ->where($config->ownerIdColumn, $owner->getKey());
                                        }

                                        return $rule
                                            ->whereNull($config->ownerTypeColumn)
                                            ->whereNull($config->ownerIdColumn);
                                    })
                                    ->helperText('Unique identifier (e.g., MY, MY-SEL)'),

                                Select::make('jurisdiction_level')
                                    ->options(['national' => 'National / federal', 'state' => 'State / province', 'county' => 'County', 'city' => 'City', 'district' => 'Special district'])
                                    ->default('national')
                                    ->required(),

                                Toggle::make('is_additive')
                                    ->label('Additive jurisdiction')
                                    ->helperText('Stack this jurisdiction with the selected base zone instead of replacing it.'),

                                Toggle::make('requires_jurisdiction_confirmation')
                                    ->label('Require jurisdiction decision')
                                    ->helperText('Required for additive county, city and special district taxes; application must confirm applicability.'),

                                Textarea::make('description')
                                    ->label('Description')
                                    ->rows(2)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),

                        Section::make('Geographic Matching')
                            ->schema([
                                Select::make('country_id')
                                    ->label('Country')
                                    ->getSearchResultsUsing(fn (string $search): array => LikeSearch::whereLike($countryClass::query(), 'name', LikeSearch::contains($search))->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                                    ->getOptionLabelUsing(static function (string $value) use ($countryClass): ?string {
                                        $name = $countryClass::query()->whereKey($value)->first(['name'])?->getAttribute('name');

                                        return is_string($name) ? $name : null;
                                    })
                                    ->searchable()
                                    ->live()
                                    ->afterStateUpdated(function (Set $set): void {
                                        $set('state_id', null);
                                        $set('area_ids', []);
                                    })
                                    ->helperText('Leave blank only for a universal jurisdiction.'),

                                Select::make('state_id')
                                    ->label('State / province')
                                    ->options(fn (Get $get): array => $stateClass::query()->where('country_id', $get('country_id'))->orderBy('name')->pluck('name', 'id')->all())
                                    ->searchable()
                                    ->disabled(fn (Get $get): bool => blank($get('country_id'))),

                                Select::make('area_ids')
                                    ->label('Addressing coverage areas')
                                    ->multiple()
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search, Get $get): array => LikeSearch::whereLike($areaClass::query()
                                        ->where('country_id', $get('country_id'))
                                        ->where('is_active', true), 'name', LikeSearch::contains($search))
                                        ->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                                    ->getOptionLabelsUsing(fn (array $values): array => $areaClass::query()->whereIn('id', $values)->pluck('name', 'id')->all())
                                    ->disabled(fn (Get $get): bool => blank($get('country_id')))
                                    ->helperText('Select canonical geographic areas. Empty means the entire selected country or state.'),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make('Settings')
                            ->schema([
                                Select::make('prices_include_tax')
                                    ->label('Prices include tax')
                                    ->options(['1' => 'Yes', '0' => 'No'])
                                    ->placeholder('Inherit default')
                                    ->formatStateUsing(fn ($state): ?string => $state === null ? null : (string) (int) $state)
                                    ->dehydrateStateUsing(fn ($state): ?bool => $state === null || $state === '' ? null : (bool) $state),

                                Select::make('shipping_taxable')
                                    ->label('Shipping taxable')
                                    ->options(['1' => 'Yes', '0' => 'No'])
                                    ->placeholder('Inherit default')
                                    ->formatStateUsing(fn ($state): ?string => $state === null ? null : (string) (int) $state)
                                    ->dehydrateStateUsing(fn ($state): ?bool => $state === null || $state === '' ? null : (bool) $state),

                                Toggle::make('is_active')
                                    ->label('Active')
                                    ->default(true),

                                Toggle::make('is_default')
                                    ->label('Default Zone')
                                    ->helperText('Used when no other zone matches'),

                                TextInput::make('priority')
                                    ->label('Priority')
                                    ->numeric()
                                    ->default(0)
                                    ->helperText('Higher = checked first'),
                            ]),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }
}
