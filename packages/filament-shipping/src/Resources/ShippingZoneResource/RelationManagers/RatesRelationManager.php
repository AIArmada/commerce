<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources\ShippingZoneResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentShipping\Actions\DeleteRateConfigurationBulkAction;
use AIArmada\FilamentShipping\Support\MoneyInput;
use AIArmada\Shipping\Features\Rates\Api\ManageRateConfiguration;
use AIArmada\Shipping\Features\Rates\Api\RatesApi;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class RatesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'rates';

    protected static ?string $recordTitleAttribute = 'name';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('method_code')
                    ->required()
                    ->maxLength(50),

                Forms\Components\Select::make('carrier_code')
                    ->options([
                        'jnt' => 'J&T Express',
                        'flat_rate' => 'Flat Rate',
                        'manual' => 'Manual',
                    ])
                    ->placeholder('All carriers'),

                Forms\Components\Select::make('calculation_type')
                    ->options([
                        'flat' => 'Flat Rate',
                        'per_kg' => 'Per Kilogram',
                        'per_item' => 'Per Item',
                        'percentage' => 'Percentage of Order',
                        'table' => 'Table Based',
                    ])
                    ->required()
                    ->live(),

                Forms\Components\TextInput::make('base_rate')
                    ->numeric()
                    ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                    ->required()
                    ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                    ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : 0),

                Forms\Components\TextInput::make('per_unit_rate')
                    ->numeric()
                    ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                    ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                    ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : 0)
                    ->visible(fn (Get $get) => in_array($get('calculation_type'), ['per_kg', 'per_item', 'percentage'])),

                Forms\Components\TextInput::make('min_charge')
                    ->numeric()
                    ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                    ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                    ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : null),

                Forms\Components\TextInput::make('max_charge')
                    ->numeric()
                    ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                    ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                    ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : null),

                Forms\Components\TextInput::make('free_shipping_threshold')
                    ->numeric()
                    ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                    ->helperText('Orders above this amount get free shipping')
                    ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                    ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : null),

                Forms\Components\Repeater::make('rate_table')
                    ->schema([
                        Forms\Components\TextInput::make('min_weight')
                            ->numeric()
                            ->suffix('g')
                            ->required(),
                        Forms\Components\TextInput::make('max_weight')
                            ->numeric()
                            ->suffix('g')
                            ->required(),
                        Forms\Components\TextInput::make('rate')
                            ->numeric()
                            ->prefix(fn (): string => MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR')))
                            ->required()
                            ->formatStateUsing(fn ($state) => $state ? $state / 100 : null)
                            ->dehydrateStateUsing(fn ($state) => $state ? MoneyInput::toMinor($state) : 0),
                    ])
                    ->columns(3)
                    ->visible(fn (Get $get) => $get('calculation_type') === 'table'),

                Grid::make()
                    ->schema([
                        Forms\Components\TextInput::make('estimated_days_min')
                            ->label('Min Days')
                            ->numeric(),
                        Forms\Components\TextInput::make('estimated_days_max')
                            ->label('Max Days')
                            ->numeric(),
                    ])
                    ->columns(2),

                Forms\Components\Toggle::make('active')
                    ->default(true),

                Forms\Components\Textarea::make('description')
                    ->rows(2),

                Section::make('Conditions')
                    ->description('Optional rules that determine when this rate applies')
                    ->schema([
                        Forms\Components\Repeater::make('conditions')
                            ->schema([
                                Forms\Components\Select::make('type')
                                    ->options([
                                        'min_weight' => 'Minimum Weight (g)',
                                        'max_weight' => 'Maximum Weight (g)',
                                        'min_order_total' => 'Minimum Order Total',
                                        'max_order_total' => 'Maximum Order Total',
                                        'min_items' => 'Minimum Items',
                                        'max_items' => 'Maximum Items',
                                    ])
                                    ->required()
                                    ->live(),

                                Forms\Components\TextInput::make('value')
                                    ->numeric()
                                    ->required()
                                    ->prefix(fn (Get $get): ?string => in_array($get('type'), ['min_order_total', 'max_order_total'])
                                        ? MoneyFormatter::symbol(config('shipping.defaults.currency', 'MYR'))
                                        : null)
                                    ->suffix(fn (Get $get): ?string => match ($get('type')) {
                                        'min_weight', 'max_weight' => 'g',
                                        default => null,
                                    })
                                    ->formatStateUsing(fn ($state, Get $get) => in_array($get('type'), ['min_order_total', 'max_order_total']) && $state
                                        ? $state / 100
                                        : $state)
                                    ->dehydrateStateUsing(fn ($state, Get $get) => in_array($get('type'), ['min_order_total', 'max_order_total']) && $state
                                        ? MoneyInput::toMinor($state)
                                        : (int) $state),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add condition')
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => match ($state['type'] ?? null) {
                                'min_weight' => 'Min Weight: ' . ($state['value'] ?? '?') . 'g',
                                'max_weight' => 'Max Weight: ' . ($state['value'] ?? '?') . 'g',
                                'min_order_total' => 'Min Order: ' . MoneyFormatter::formatMinor((int) ($state['value'] ?? 0), config('shipping.defaults.currency', 'MYR')),
                                'max_order_total' => 'Max Order: ' . MoneyFormatter::formatMinor((int) ($state['value'] ?? 0), config('shipping.defaults.currency', 'MYR')),
                                'min_items' => 'Min Items: ' . ($state['value'] ?? '?'),
                                'max_items' => 'Max Items: ' . ($state['value'] ?? '?'),
                                default => null,
                            }),
                    ])
                    ->collapsed(),
            ]);
    }

    public function table(Table $table): Table
    {
        $canManageRates = function (): bool {
            $user = auth()->user();

            if ($user === null) {
                return false;
            }

            $owner = $this->getOwnerRecord();

            return $user->can('manageRates', $owner);
        };

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('method_code')
                    ->badge()
                    ->searchable(),

                Tables\Columns\TextColumn::make('carrier_code')
                    ->badge()
                    ->color('info')
                    ->placeholder('All'),

                Tables\Columns\TextColumn::make('calculation_type')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'flat' => 'success',
                        'per_kg' => 'info',
                        'per_item' => 'warning',
                        'percentage' => 'primary',
                        'table' => 'gray',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('base_rate')
                    ->formatStateUsing(fn (mixed $state): string => app(RatesApi::class)->formattedBaseRate((int) $state))
                    ->sortable(),

                Tables\Columns\TextColumn::make('delivery_estimate')
                    ->label('Delivery')
                    ->getStateUsing(fn (Model $record): ?string => app(RatesApi::class)->deliveryEstimate(
                        is_numeric($record->getAttribute('estimated_days_min')) ? (int) $record->getAttribute('estimated_days_min') : null,
                        is_numeric($record->getAttribute('estimated_days_max')) ? (int) $record->getAttribute('estimated_days_max') : null,
                    ))
                    ->placeholder('-'),

                Tables\Columns\IconColumn::make('active')
                    ->boolean(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('active'),

                Tables\Filters\SelectFilter::make('calculation_type')
                    ->options([
                        'flat' => 'Flat Rate',
                        'per_kg' => 'Per Kilogram',
                        'per_item' => 'Per Item',
                        'percentage' => 'Percentage',
                        'table' => 'Table Based',
                    ]),
            ])
            ->headerActions([
                CreateAction::make()
                    ->authorize($canManageRates)
                    ->using(function (array $data): Model {
                        $id = app(ManageRateConfiguration::class)->createRate((string) $this->getOwnerRecord()->getKey(), $data);

                        return $this->relatedRecord($id);
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->authorize($canManageRates)
                    ->using(function (Model $record, array $data): Model {
                        unset($data['zone_id']);
                        app(ManageRateConfiguration::class)->updateRate((string) $record->getKey(), $data);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->authorize($canManageRates)
                    ->using(fn (Model $record): bool => app(ManageRateConfiguration::class)->deleteRate((string) $record->getKey())),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteRateConfigurationBulkAction::make()
                        ->authorize($canManageRates),
                ]),
            ]);
    }

    private function relatedRecord(string $id): Model
    {
        $relationship = $this->getRelationship();

        if ($relationship instanceof Relation) {
            return $relationship->getQuery()->findOrFail($id);
        }

        return $relationship->findOrFail($id);
    }
}
