<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\FilamentCustomers\Resources\SegmentResource\Pages;
use AIArmada\FilamentCustomers\Resources\SegmentResource\Schemas\SegmentForm;
use AIArmada\FilamentCustomers\Resources\SegmentResource\Tables\SegmentsTable;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class SegmentResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(SegmentationApi::class)->segmentModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-user-group';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-customers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-customers.resources.navigation_sort.segments');

        return is_numeric($sort) ? (int) $sort : null;
    }

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationBadge(): ?string
    {
        $count = OwnerCache::remember(
            OwnerUiScope::resolveOwner(static::getModel()),
            'filament-customers.nav-badge.active-segments',
            CarbonImmutable::now()->addSeconds(30),
            function (): int {
                return OwnerUiScope::apply(static::getModel()::query(), includeGlobal: false)
                    ->whereNull('deactivated_at')
                    ->count();
            },
        );

        return $count > 0 ? (string) $count : null;
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        return OwnerUiScope::apply($query, includeGlobal: false);
    }

    public static function form(Schema $schema): Schema
    {
        return SegmentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SegmentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSegments::route('/'),
            'create' => Pages\CreateSegment::route('/create'),
            'view' => Pages\ViewSegment::route('/{record}'),
            'edit' => Pages\EditSegment::route('/{record}/edit'),
        ];
    }
}
