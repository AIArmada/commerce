<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\FilamentTax\Resources\TaxExemptionResource\Pages;
use AIArmada\FilamentTax\Resources\TaxExemptionResource\Schemas\TaxExemptionForm;
use AIArmada\FilamentTax\Resources\TaxExemptionResource\Tables\TaxExemptionsTable;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\ExemptableEntityQuery;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use UnitEnum;

final class TaxExemptionResource extends Resource
{
    protected static ?string $model = TaxExemption::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-shield-exclamation';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-tax.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-tax.resources.navigation_sort.exemptions');

        return is_numeric($sort) ? (int) $sort : null;
    }

    protected static ?string $recordTitleAttribute = 'certificate_number';

    /**
     * @return Builder<TaxExemption>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = OwnerUiScope::apply(TaxExemption::query(), includeGlobal: false);

        return $query->whereIn('exemptable_type', array_keys(ExemptableEntityQuery::types()))
            ->with(['exemptable' => static function (MorphTo $relation): void {
                ExemptableEntityQuery::constrainMorph($relation);
            }, 'taxZone']);
    }

    public static function form(Schema $schema): Schema
    {
        return TaxExemptionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TaxExemptionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTaxExemptions::route('/'),
            'create' => Pages\CreateTaxExemption::route('/create'),
            'view' => Pages\ViewTaxExemption::route('/{record}'),
            'edit' => Pages\EditTaxExemption::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $expiring = (int) OwnerCache::remember(
            OwnerUiScope::resolveOwner(TaxExemption::class),
            'filament-tax.nav-badge.expiring-exemptions',
            CarbonImmutable::now()->addSeconds(30),
            function (): int {
                return (int) OwnerUiScope::apply(TaxExemption::query(), includeGlobal: false)
                    ->expiringWithin(30)
                    ->count();
            }
        );

        return $expiring > 0 ? (string) $expiring : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }
}
