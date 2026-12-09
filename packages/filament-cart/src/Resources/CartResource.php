<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentCart\Resources\CartResource\Pages\ListCarts;
use AIArmada\FilamentCart\Resources\CartResource\Pages\ViewCart;
use AIArmada\FilamentCart\Resources\CartResource\RelationManagers\ConditionsRelationManager;
use AIArmada\FilamentCart\Resources\CartResource\RelationManagers\ItemsRelationManager;
use AIArmada\FilamentCart\Resources\CartResource\Schemas\CartForm;
use AIArmada\FilamentCart\Resources\CartResource\Schemas\CartInfolist;
use AIArmada\FilamentCart\Resources\CartResource\Tables\CartsTable;
use AIArmada\FilamentCart\Support\OwnerScopedCacheContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class CartResource extends Resource
{
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SnapshotsApi::class)->snapshotModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?string $recordTitleAttribute = 'identifier';

    protected static ?string $navigationLabel = 'Carts';

    protected static ?string $modelLabel = 'Cart';

    protected static ?string $pluralModelLabel = 'Carts';

    public static function form(Schema $schema): Schema
    {
        return CartForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CartInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CartsTable::configure($table);
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $snapshots = app(SnapshotsApi::class);
        $model = $snapshots->snapshotModelClass();

        return $model::query()->forOwner(includeGlobal: $snapshots->includeGlobalRecords());
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
            ConditionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCarts::route('/'),
            'view' => ViewCart::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $snapshots = app(SnapshotsApi::class);
        $context = OwnerScopedCacheContext::for(
            'filament-cart.nav.carts-count',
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
        return 'primary';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cart.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-cart.resources.navigation_sort.carts', 30);
    }
}
