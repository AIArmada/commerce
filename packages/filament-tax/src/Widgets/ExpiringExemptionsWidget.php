<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Widgets;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\ExemptableEntityQuery;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;

final class ExpiringExemptionsWidget extends BaseWidget
{
    protected static ?string $heading = 'Expiring Exemptions (30 Days)';

    protected int | string | array $columnSpan = 'full';

    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null
            && FilamentGate::allowsFor($actor, 'viewAny', TaxExemption::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
            ->columns([
                TextColumn::make('exemptable_id')
                    ->label('Entity')
                    ->state(fn (TaxExemption $record): ?string => $record->exemptable === null ? null : ExemptableEntityQuery::label($record->exemptable)),

                TextColumn::make('certificate_number')
                    ->label('Certificate #')
                    ->searchable(),

                TextColumn::make('reason')
                    ->label('Reason')
                    ->limit(30),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->date('d M Y')
                    ->description(fn (TaxExemption $record): string => $record->expires_at?->diffForHumans() ?? '')
                    ->color('warning'),
            ])
            ->paginated([5, 10])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No expiring exemptions')
            ->emptyStateDescription('All exemptions are valid for more than 30 days.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }

    /**
     * @return Builder<TaxExemption>
     */
    protected function getTableQuery(): Builder
    {
        return ExemptableEntityQuery::registered(OwnerUiScope::apply(TaxExemption::query(), includeGlobal: false))
            ->with(['exemptable' => static function (MorphTo $relation): void {
                ExemptableEntityQuery::constrainMorph($relation);
            }])
            ->expiringWithin(30)
            ->orderBy('expires_at');
    }
}
