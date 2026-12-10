<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages\CreateInventoryBatch;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages\EditInventoryBatch;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages\ListInventoryBatches;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Pages\ViewInventoryBatch;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Schemas\InventoryBatchForm;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Schemas\InventoryBatchInfolist;
use AIArmada\FilamentInventory\Resources\InventoryBatchResource\Tables\InventoryBatchesTable;
use AIArmada\Inventory\Enums\BatchStatus;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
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

final class InventoryBatchResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TraceabilityApi::class)->inventoryBatchModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'location.owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'batch_number';

    protected static ?string $navigationLabel = 'Batches';

    protected static ?string $modelLabel = 'Batch';

    protected static ?string $pluralModelLabel = 'Batches';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return InventoryOwnerScope::applyToLocationQuery(
            $query->with('location')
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
        return InventoryBatchForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return InventoryBatchInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InventoryBatchesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryBatches::route('/'),
            'create' => CreateInventoryBatch::route('/create'),
            'view' => ViewInventoryBatch::route('/{record}'),
            'edit' => EditInventoryBatch::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = OwnerCache::remember(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-inventory.nav-badge.batch-expiring',
            30,
            fn (): int => self::getEloquentQuery()
                ->where('status', BatchStatus::Active->value)
                ->where(function (Builder $query): void {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', CarbonImmutable::now());
                })
                ->whereRaw('(quantity_on_hand - quantity_reserved) > 0')
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', $now = CarbonImmutable::now())
                ->where('expires_at', '<=', $now->addDays(30))
                ->count()
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-inventory.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-inventory.resources.navigation_sort.batches', 50);
    }
}
