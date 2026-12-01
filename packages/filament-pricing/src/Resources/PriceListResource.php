<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Resources;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentPricing\Resources\PriceListResource\Pages;
use AIArmada\FilamentPricing\Resources\PriceListResource\RelationManagers;
use AIArmada\FilamentPricing\Resources\PriceListResource\Schemas\PriceListForm;
use AIArmada\FilamentPricing\Resources\PriceListResource\Schemas\PriceListInfolist;
use AIArmada\FilamentPricing\Resources\PriceListResource\Tables\PriceListsTable;
use AIArmada\Pricing\Models\PriceList;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class PriceListResource extends Resource
{
    protected static ?string $model = PriceList::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-currency-dollar';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-pricing.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-pricing.resources.navigation_sort.price_lists');

        return is_numeric($sort) ? (int) $sort : null;
    }

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return Builder<PriceList>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<PriceList> $query */
        $query = parent::getEloquentQuery();

        if (! OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
            return $query;
        }

        $owner = self::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        /** @var Builder<PriceList> $scoped */
        $scoped = $query->forOwner(
            $owner,
            OwnerScopeConfigFactory::fromConfig('pricing.owner')->includeGlobal,
        );

        return $scoped;
    }

    private static function resolveOwner(): ?Model
    {
        if (! OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
            return null;
        }

        return OwnerContext::resolve();
    }

    public static function form(Schema $schema): Schema
    {
        return PriceListForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return PriceListInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PriceListsTable::configure($table);
    }

    public static function getRelations(): array
    {
        if (! class_exists('\\AIArmada\\Products\\Models\\Product') || ! class_exists('\\AIArmada\\Products\\Models\\Variant')) {
            return [];
        }

        return [
            RelationManagers\PricesRelationManager::class,
            RelationManagers\TiersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPriceLists::route('/'),
            'create' => Pages\CreatePriceList::route('/create'),
            'view' => Pages\ViewPriceList::route('/{record}'),
            'edit' => Pages\EditPriceList::route('/{record}/edit'),
        ];
    }
}
