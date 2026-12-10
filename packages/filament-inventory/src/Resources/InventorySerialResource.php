<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\CreateInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\EditInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\ListInventorySerials;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\ViewInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Schemas\InventorySerialForm;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Schemas\InventorySerialInfolist;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Tables\InventorySerialsTable;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class InventorySerialResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TraceabilityApi::class)->inventorySerialModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'location.owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?string $recordTitleAttribute = 'serial_number';

    protected static ?string $navigationLabel = 'Serial Numbers';

    protected static ?string $modelLabel = 'Serial';

    protected static ?string $pluralModelLabel = 'Serial Numbers';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return InventoryOwnerScope::applyToLocationQuery(
            $query->with([
                'location',
                'batch',
            ])
        );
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
        return InventorySerialForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return InventorySerialInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InventorySerialsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventorySerials::route('/'),
            'create' => CreateInventorySerial::route('/create'),
            'view' => ViewInventorySerial::route('/{record}'),
            'edit' => EditInventorySerial::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $query = self::getEloquentQuery()->where('status', app(TraceabilityApi::class)->availableSerialStatus())->toBase();
        $count = OwnerCache::rememberQueryCount(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-inventory.nav-badge.serials',
            30,
            $query,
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
        return config('filament-inventory.resources.navigation_sort.serials', 60);
    }
}
