<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource\Pages\ListInventoryAllocations;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource\Pages\ViewInventoryAllocation;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource\Schemas\InventoryAllocationInfolist;
use AIArmada\FilamentInventory\Resources\InventoryAllocationResource\Tables\InventoryAllocationsTable;
use AIArmada\Inventory\Features\Reservations\Api\ReservationsApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class InventoryAllocationResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ReservationsApi::class)->inventoryAllocationModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'location.owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Allocations';

    protected static ?string $modelLabel = 'Allocation';

    protected static ?string $pluralModelLabel = 'Allocations';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return InventoryOwnerScope::applyToLocationQuery(
            $query->with(['location', 'level'])
        );
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return InventoryAllocationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InventoryAllocationsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryAllocations::route('/'),
            'view' => ViewInventoryAllocation::route('/{record}'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $expiredCount = OwnerCache::remember(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-inventory.nav-badge.allocation-expired',
            30,
            fn (): int => self::getEloquentQuery()
                ->where('expires_at', '<', CarbonImmutable::now())
                ->count()
        );

        return $expiredCount > 0 ? (string) $expiredCount : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-inventory.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-inventory.resources.navigation_sort.allocations', 40);
    }
}
