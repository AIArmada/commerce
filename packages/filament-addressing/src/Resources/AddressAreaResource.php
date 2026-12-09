<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Resources;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentAddressing\RelationManagers\AreaAliasesRelationManager;
use AIArmada\FilamentAddressing\RelationManagers\AreaPostalCodesRelationManager;
use AIArmada\FilamentAddressing\RelationManagers\AreaRolesRelationManager;
use AIArmada\FilamentAddressing\RelationManagers\AreaStateLinksRelationManager;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource\Pages\CreateAddressArea;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource\Pages\EditAddressArea;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource\Pages\ListAddressAreas;
use AIArmada\FilamentAddressing\Resources\AddressAreaResource\Pages\ViewAddressArea;
use AIArmada\FilamentAddressing\Schemas\AddressAreaFormSchema;
use AIArmada\FilamentAddressing\Tables\AddressAreaTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

final class AddressAreaResource extends Resource
{
    protected static ?string $slug = 'areas';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-map';

    public static function getNavigationLabel(): string
    {
        return 'Areas';
    }

    public static function getModelLabel(): string
    {
        return 'Area';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Areas';
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-addressing.navigation.group');
    }

    public static function getNavigationIcon(): BackedEnum | string | null
    {
        return config('filament-addressing.navigation.icons.areas', parent::getNavigationIcon());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && (bool) config('filament-addressing.navigation.enabled', true);
    }

    public static function getNavigationSort(): int
    {
        return config('filament-addressing.navigation.sort', 80) + 1;
    }

    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(config('filament-addressing.resources.areas.model') ?? app(GeographyAdminApi::class)->areaModelClass());
    }

    public static function table(Table $table): Table
    {
        return AddressAreaTable::make($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AddressAreaFormSchema::infolist($schema);
    }

    public static function form(Schema $schema): Schema
    {
        return AddressAreaFormSchema::form($schema);
    }

    public static function getRelations(): array
    {
        return [
            AreaAliasesRelationManager::class,
            AreaRolesRelationManager::class,
            AreaStateLinksRelationManager::class,
            AreaPostalCodesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        $pages = [
            'index' => ListAddressAreas::route('/'),
        ];

        if (! self::isReadOnly()) {
            $pages['create'] = CreateAddressArea::route('/create');
            $pages['edit'] = EditAddressArea::route('/{record}/edit');
        }

        $pages['view'] = ViewAddressArea::route('/{record}');

        return $pages;
    }

    public static function isReadOnly(): bool
    {
        return (bool) config('filament-addressing.resources.areas.read_only', false);
    }
}
