<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource\Pages;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource\Schemas\SignalSegmentForm;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalSegmentResource\Tables\SignalSegmentTable;
use AIArmada\Signals\Features\Reporting\Api\SegmentAdministration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class SignalSegmentResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SegmentAdministration::class)->segmentModelClass());
    }

    protected static ?string $modelLabel = 'Audience segment';

    protected static ?string $pluralModelLabel = 'Audience segments';

    protected static ?string $navigationLabel = 'Audience Segments';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-users';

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
        return (int) config('filament-signals.resources.navigation_sort.segments', 31);
    }

    public static function form(Schema $schema): Schema
    {
        return SignalSegmentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SignalSegmentTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSignalSegments::route('/'),
            'create' => Pages\CreateSignalSegment::route('/create'),
            'edit' => Pages\EditSignalSegment::route('/{record}/edit'),
        ];
    }
}
