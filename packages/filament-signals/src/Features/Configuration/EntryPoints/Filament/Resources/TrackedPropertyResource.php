<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Pages;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Schemas\TrackedPropertyForm;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\TrackedPropertyResource\Tables\TrackedPropertyTable;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class TrackedPropertyResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(PropertyAdministration::class)->trackedPropertyModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-rss';

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $modelClass = static::getModel();

        return OwnerUiScope::apply($modelClass::query(), includeGlobal: false);
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.properties', 30);
    }

    public static function form(Schema $schema): Schema
    {
        return TrackedPropertyForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TrackedPropertyTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTrackedProperties::route('/'),
            'create' => Pages\CreateTrackedProperty::route('/create'),
            'edit' => Pages\EditTrackedProperty::route('/{record}/edit'),
        ];
    }
}
