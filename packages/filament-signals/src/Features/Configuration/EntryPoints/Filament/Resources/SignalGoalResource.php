<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Pages;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Schemas\SignalGoalForm;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource\Tables\SignalGoalTable;
use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Reporting\Api\GoalAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SignalGoalResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(GoalAdministration::class)->goalModelClass());
    }

    protected static ?string $modelLabel = 'Goal';

    protected static ?string $pluralModelLabel = 'Goals';

    protected static ?string $navigationLabel = 'Goals';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-trophy';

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
        return (int) config('filament-signals.resources.navigation_sort.goals', 31);
    }

    public static function form(Schema $schema): Schema
    {
        return SignalGoalForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SignalGoalTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSignalGoals::route('/'),
            'create' => Pages\CreateSignalGoal::route('/create'),
            'edit' => Pages\EditSignalGoal::route('/{record}/edit'),
        ];
    }
}
