<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Pages;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Schemas\SignalAlertLogForm;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertLogResource\Tables\SignalAlertLogTable;
use AIArmada\Signals\Features\Alerts\Api\AlertLogAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SignalAlertLogResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(AlertLogAdministration::class)->alertLogModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bell';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $modelClass = static::getModel();
        $query = OwnerUiScope::apply($modelClass::query(), includeGlobal: false)->with('alertRule');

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
        return (int) config('filament-signals.resources.navigation_sort.alert_logs', 34);
    }

    public static function form(Schema $schema): Schema
    {
        return SignalAlertLogForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SignalAlertLogTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSignalAlertLogs::route('/'),
        ];
    }
}
