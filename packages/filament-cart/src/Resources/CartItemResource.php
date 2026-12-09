<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentCart\Resources\CartItemResource\Pages\ListCartItems;
use AIArmada\FilamentCart\Resources\CartItemResource\Pages\ViewCartItem;
use AIArmada\FilamentCart\Resources\CartItemResource\Schemas\CartItemForm;
use AIArmada\FilamentCart\Resources\CartItemResource\Tables\CartItemsTable;
use AIArmada\FilamentCart\Support\OwnerScopedCacheContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class CartItemResource extends Resource
{
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SnapshotsApi::class)->snapshotItemModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Cart Items';

    protected static ?string $modelLabel = 'Cart Item';

    protected static ?string $pluralModelLabel = 'Cart Items';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cart.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-cart.resources.navigation_sort.cart_items');
    }

    public static function form(Schema $schema): Schema
    {
        return CartItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CartItemsTable::configure($table);
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        $snapshots = app(SnapshotsApi::class);
        $snapshotModel = $snapshots->snapshotModelClass();

        return $query
            ->with('cart')
            ->whereIn('cart_id', $snapshotModel::query()->forOwner(includeGlobal: $snapshots->includeGlobalRecords())->select('id'));
    }

    public static function getRelations(): array
    {
        return [
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCartItems::route('/'),
            'view' => ViewCartItem::route('/{record}'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $snapshots = app(SnapshotsApi::class);
        $context = OwnerScopedCacheContext::for(
            'filament-cart.nav.cart-items-count',
            $snapshots->includeGlobalRecords(),
            $snapshots->ownerScopingEnabled(),
        );

        $count = (int) OwnerCache::remember(
            $context->owner,
            $context->key,
            30,
            fn (): int => self::getEloquentQuery()->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'info';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @param  Model  $record
     */
    public static function canEdit($record): bool
    {
        return false;
    }

    /**
     * @param  Model  $record
     */
    public static function canDelete($record): bool
    {
        return false;
    }
}
