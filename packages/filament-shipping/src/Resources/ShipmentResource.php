<?php

declare(strict_types=1);

namespace AIArmada\FilamentShipping\Resources;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentShipping\Resources\ShipmentResource\Pages;
use AIArmada\FilamentShipping\Resources\ShipmentResource\RelationManagers;
use AIArmada\FilamentShipping\Resources\ShipmentResource\Schemas\ShipmentForm;
use AIArmada\FilamentShipping\Resources\ShipmentResource\Tables\ShipmentsTable;
use AIArmada\FilamentShipping\Support\OwnerScopedQuery;
use AIArmada\Shipping\Features\Shipments\Api\ShipmentsApi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ShipmentResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ShipmentsApi::class)->shipmentModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTruck;

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-shipping.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return (int) config('filament-shipping.resources.navigation_sort.shipments');
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return OwnerScopedQuery::apply($query);
    }

    public static function form(Schema $schema): Schema
    {
        return ShipmentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ShipmentsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\EventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShipments::route('/'),
            'create' => Pages\CreateShipment::route('/create'),
            'view' => Pages\ViewShipment::route('/{record}'),
            'edit' => Pages\EditShipment::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getCarrierOptions(): array
    {
        return app(ShipmentsApi::class)->carrierOptions();
    }
}
