<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Pages;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Schemas\SavedSignalReportForm;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource\Tables\SavedSignalReportTable;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Reporting\Api\SavedReportAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SavedSignalReportResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SavedReportAdministration::class)->savedReportModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bookmark-square';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return Builder<Model> */
    public static function getEloquentQuery(): Builder
    {
        $modelClass = static::getModel();
        $query = OwnerUiScope::apply($modelClass::query(), includeGlobal: false)->with('segment');

        /** @var class-string<Model> $propertyClass */
        $propertyClass = ModelClassGuard::assertModelClass(app(PropertyAdministration::class)->trackedPropertyModelClass());
        $property = OwnerUiScope::apply($propertyClass::query(), includeGlobal: false);
        $property->select($property->getModel()->qualifyColumn('name'))
            ->whereColumn($property->getModel()->qualifyColumn('id'), $query->getModel()->qualifyColumn('tracked_property_id'));

        return $query->select($query->getModel()->qualifyColumn('*'))->addSelect(['tracked_property_name' => $property]);
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.saved_reports', 32);
    }

    public static function form(Schema $schema): Schema
    {
        return SavedSignalReportForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SavedSignalReportTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSavedSignalReports::route('/'),
            'create' => Pages\CreateSavedSignalReport::route('/create'),
            'edit' => Pages\EditSavedSignalReport::route('/{record}/edit'),
        ];
    }
}
