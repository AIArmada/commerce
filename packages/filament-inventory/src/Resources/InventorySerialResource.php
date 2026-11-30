<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\CreateInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\EditInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\ListInventorySerials;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Pages\ViewInventorySerial;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Schemas\InventorySerialForm;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Schemas\InventorySerialInfolist;
use AIArmada\FilamentInventory\Resources\InventorySerialResource\Tables\InventorySerialsTable;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\States\Available;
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
    protected static ?string $model = InventorySerial::class;

    protected static ?string $tenantOwnershipRelationshipName = 'location.owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static ?string $recordTitleAttribute = 'serial_number';

    protected static ?string $navigationLabel = 'Serial Numbers';

    protected static ?string $modelLabel = 'Serial';

    protected static ?string $pluralModelLabel = 'Serial Numbers';

    /**
     * @return Builder<InventorySerial>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<InventorySerial> $query */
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
        return $record instanceof InventorySerial
            && parent::canView($record)
            && OwnerUiScope::canAccessRecord($record);
    }

    public static function canCreate(): bool
    {
        return parent::canCreate() && OwnerUiScope::canCreate(static::getModel());
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof InventorySerial
            && parent::canEdit($record)
            && OwnerUiScope::canMutateRecord($record);
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof InventorySerial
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
        $query = self::getEloquentQuery()->where('status', Available::getMorphClass())->toBase();
        $count = OwnerCache::remember(
            OwnerUiScope::resolveOwner(InventorySerial::class),
            'filament-inventory.nav-badge.serials.' . hash('sha256', serialize([$query->getConnection()->getName(), $query->toSql(), $query->getBindings()])),
            30,
            fn (): int => $query->count(),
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
