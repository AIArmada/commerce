<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources\InventorySerialResource\Schemas;

use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\FilamentInventory\Support\TraceabilityLevelSelect;
use AIArmada\Inventory\Enums\SerialCondition;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

final class InventorySerialForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Serial Information')
                ->schema([
                    TraceabilityLevelSelect::make(),
                    Grid::make(2)
                        ->schema([
                            TextInput::make('serial_number')
                                ->label('Serial Number')
                                ->required()
                                ->maxLength(255)
                                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, InventorySerial::class)),

                            Select::make('location_id')
                                ->label('Location')
                                ->visibleOn('edit')
                                ->disabled()
                                ->dehydrated(false)
                                ->relationship(
                                    name: 'location',
                                    titleAttribute: 'name',
                                    modifyQueryUsing: fn (Builder $query): Builder => InventoryOwnerScope::applyToLocationQuery($query),
                                )
                                ->searchable()
                                ->optionsLimit(50),

                            Select::make('batch_id')
                                ->label('Batch')
                                ->disabledOn('edit')
                                ->dehydrated(fn (string $operation): bool => $operation !== 'edit')
                                ->relationship(
                                    name: 'batch',
                                    titleAttribute: 'batch_number',
                                    modifyQueryUsing: fn (Builder $query): Builder => InventoryOwnerScope::forMutation($query),
                                )
                                ->searchable()
                                ->optionsLimit(50),

                            Select::make('status')
                                ->label('Status')
                                ->disabled()
                                ->dehydrated(false)
                                ->options(SerialStatus::options())
                                ->required()
                                ->default(Available::getMorphClass()),

                            Select::make('condition')
                                ->label('Condition')
                                ->disabledOn('edit')
                                ->dehydrated(fn (string $operation): bool => $operation !== 'edit')
                                ->options(collect(SerialCondition::cases())->mapWithKeys(
                                    fn (SerialCondition $condition) => [$condition->value => $condition->label()]
                                ))
                                ->required()
                                ->default(SerialCondition::New->value),
                        ]),
                ]),

            Section::make('Cost & Warranty')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextInput::make('unit_cost_minor')
                                ->label('Unit Cost (Minor)')
                                ->integer()
                                ->minValue(0)
                                ->prefix(config('inventory.defaults.currency', 'MYR')),

                            DatePicker::make('warranty_expires_at')
                                ->label('Warranty Expires')
                                ->disabledOn('edit')
                                ->dehydrated(fn (string $operation): bool => $operation !== 'edit'),
                        ]),
                ]),

            Section::make('Order Information')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextInput::make('order_id')
                                ->label('Order ID')
                                ->visibleOn('edit')
                                ->disabled()
                                ->dehydrated(false)
                                ->maxLength(36),

                            TextInput::make('customer_id')
                                ->label('Customer ID')
                                ->visibleOn('edit')
                                ->disabled()
                                ->dehydrated(false)
                                ->maxLength(36),
                        ]),
                ])
                ->collapsible(),

            Section::make('Dates')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            DatePicker::make('received_at')
                                ->label('Received Date')
                                ->default(CarbonImmutable::now()),

                            DatePicker::make('sold_at')
                                ->label('Sold Date')
                                ->visibleOn('edit')
                                ->disabled()
                                ->dehydrated(false),
                        ]),
                ])
                ->collapsible(),
        ]);
    }
}
