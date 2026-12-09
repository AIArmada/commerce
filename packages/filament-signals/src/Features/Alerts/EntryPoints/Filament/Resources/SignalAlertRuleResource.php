<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertRuleResource\Pages;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertRuleResource\Schemas\SignalAlertRuleForm;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Resources\SignalAlertRuleResource\Tables\SignalAlertRuleTable;
use AIArmada\Signals\Features\Alerts\Api\AlertRuleAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SignalAlertRuleResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(AlertRuleAdministration::class)->alertRuleModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $modelClass = static::getModel();
        $query = OwnerUiScope::apply($modelClass::query(), includeGlobal: false);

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
        return (int) config('filament-signals.resources.navigation_sort.alert_rules', 33);
    }

    public static function form(Schema $schema): Schema
    {
        return SignalAlertRuleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SignalAlertRuleTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSignalAlertRules::route('/'),
            'create' => Pages\CreateSignalAlertRule::route('/create'),
            'edit' => Pages\EditSignalAlertRule::route('/{record}/edit'),
        ];
    }
}
