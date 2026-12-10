<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Widgets;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentInventory\Actions\ApproveReorderSuggestionAction;
use AIArmada\FilamentInventory\Actions\RejectReorderSuggestionAction;
use AIArmada\Inventory\Enums\ReorderSuggestionStatus;
use AIArmada\Inventory\Features\Replenishment\Api\ReplenishmentApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class ReorderSuggestionsWidget extends TableWidget
{
    protected static ?int $sort = 40;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Reorder Suggestions';

    public static function canView(): bool
    {
        return (bool) config('filament-inventory.features.reorder_suggestions_widget', true)
            && Gate::allows('viewAny', app(ReplenishmentApi::class)->inventoryReorderSuggestionModelClass());
    }

    /**
     * @return class-string<Model>
     */
    private static function reorderSuggestionModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(ReplenishmentApi::class)->inventoryReorderSuggestionModelClass());
    }

    public function table(Table $table): Table
    {
        $model = self::reorderSuggestionModelClass();

        $query = InventoryOwnerScope::applyToLocationQuery(
            $model::query()
                ->where('status', ReorderSuggestionStatus::Pending->value)
                ->orderByRaw("CASE urgency WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 WHEN 'low' THEN 4 ELSE 5 END")
                ->with(['location', 'supplierLeadtime'])
        );

        if (InventoryOwnerScope::isEnabled()) {
            $includeNullLocation = InventoryOwnerScope::includeGlobal() || InventoryOwnerScope::resolveOwner() === null;

            if (! $includeNullLocation) {
                $query->whereNotNull('location_id');
            }
        }

        return $table
            ->query($query)
            ->defaultPaginationPageOption(10)
            ->columns([
                TextColumn::make('inventoryable_type')
                    ->label('Product Type')
                    ->formatStateUsing(fn (string $state): string => class_basename($state))
                    ->toggleable(),

                TextColumn::make('location.name')
                    ->label('Location')
                    ->placeholder('All locations'),

                TextColumn::make('current_stock')
                    ->label('Current')
                    ->numeric()
                    ->alignEnd(),

                TextColumn::make('reorder_point')
                    ->label('Reorder Point')
                    ->numeric()
                    ->alignEnd(),

                TextColumn::make('suggested_quantity')
                    ->label('Suggested Qty')
                    ->numeric()
                    ->alignEnd()
                    ->weight('bold'),

                TextColumn::make('expected_stockout_date')
                    ->label('Stockout Date')
                    ->date()
                    ->placeholder('Unknown')
                    ->color(fn ($record): string => match (true) {
                        $record?->expected_stockout_date === null => 'gray',
                        $record->expected_stockout_date->isPast() => 'danger',
                        $record->expected_stockout_date->diffInDays(CarbonImmutable::now()) <= 7 => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('urgency')
                    ->badge()
                    ->color(fn ($record): string => $record->urgency->color()),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($record): string => $record->status->color()),
            ])
            ->actions([
                ApproveReorderSuggestionAction::make()
                    ->authorize('update'),
                RejectReorderSuggestionAction::make()
                    ->authorize('update'),
            ])
            ->emptyStateHeading('No Pending Suggestions')
            ->emptyStateDescription('All stock levels are healthy.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
