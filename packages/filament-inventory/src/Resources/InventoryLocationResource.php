<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Pages\CreateInventoryLocation;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Pages\EditInventoryLocation;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Pages\ListInventoryLocations;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Pages\ViewInventoryLocation;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Schemas\InventoryLocationForm;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Schemas\InventoryLocationInfolist;
use AIArmada\FilamentInventory\Resources\InventoryLocationResource\Tables\InventoryLocationsTable;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class InventoryLocationResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(StockApi::class)->inventoryLocationModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Locations';

    protected static ?string $modelLabel = 'Location';

    protected static ?string $pluralModelLabel = 'Locations';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return InventoryOwnerScope::applyToLocationQuery($query);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withCount('inventoryLevels')
            ->withSum('inventoryLevels', 'quantity_on_hand')
            ->withSum('inventoryLevels', 'quantity_reserved');
    }

    public static function canViewAny(): bool
    {
        return parent::canViewAny() && OwnerUiScope::canCreate(static::getModel());
    }

    public static function canView(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass
            && parent::canView($record)
            && OwnerUiScope::canAccessRecord($record);
    }

    public static function canCreate(): bool
    {
        return parent::canCreate() && OwnerUiScope::canCreate(static::getModel());
    }

    public static function canEdit(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass
            && parent::canEdit($record)
            && OwnerUiScope::canMutateRecord($record);
    }

    public static function canDelete(Model $record): bool
    {
        $modelClass = static::getModel();

        return $record instanceof $modelClass
            && parent::canDelete($record)
            && OwnerUiScope::canMutateRecord($record);
    }

    public static function canDeleteAny(): bool
    {
        return parent::canDeleteAny() && OwnerUiScope::canCreate(static::getModel());
    }

    public static function form(Schema $schema): Schema
    {
        return InventoryLocationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return InventoryLocationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InventoryLocationsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryLocations::route('/'),
            'create' => CreateInventoryLocation::route('/create'),
            'view' => ViewInventoryLocation::route('/{record}'),
            'edit' => EditInventoryLocation::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = OwnerCache::remember(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-inventory.nav-badge.location-active',
            30,
            fn (): int => self::getEloquentQuery()->where('is_active', true)->count()
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'success';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-inventory.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-inventory.resources.navigation_sort.locations', 10);
    }
}
