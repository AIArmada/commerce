<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Widgets;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Inventory\Features\Backorders\Api\BackordersApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

final class BackordersWidget extends TableWidget
{
    protected static ?int $sort = 50;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Open Backorders';

    public static function canView(): bool
    {
        return config('filament-inventory.features.backorders_widget', true)
            && Gate::allows('viewAny', app(BackordersApi::class)->inventoryBackorderModelClass());
    }

    /**
     * @return class-string<Model>
     */
    private static function backorderModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(BackordersApi::class)->inventoryBackorderModelClass());
    }

    public function table(Table $table): Table
    {
        $model = self::backorderModelClass();

        $query = InventoryOwnerScope::applyToLocationQuery(
            $model::query()
                ->whereIn('status', app(BackordersApi::class)->openStatuses())
                ->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 WHEN 'low' THEN 4 ELSE 5 END")
                ->with(['location'])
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

                TextColumn::make('order_id')
                    ->label('Order')
                    ->placeholder('No order')
                    ->searchable(),

                TextColumn::make('location.name')
                    ->label('Location')
                    ->placeholder('Any location'),

                TextColumn::make('quantity_requested')
                    ->label('Requested')
                    ->numeric()
                    ->alignEnd(),

                TextColumn::make('quantity_fulfilled')
                    ->label('Fulfilled')
                    ->numeric()
                    ->alignEnd(),

                TextColumn::make('quantityRemaining')
                    ->label('Remaining')
                    ->state(fn ($record): int => $record->quantityRemaining())
                    ->numeric()
                    ->alignEnd()
                    ->weight('bold'),

                TextColumn::make('promised_at')
                    ->label('Promised')
                    ->date()
                    ->placeholder('Not set')
                    ->color(fn ($record): string => match (true) {
                        $record?->promised_at === null => 'gray',
                        $record->isOverdue() => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('priority')
                    ->badge()
                    ->color(fn ($record): string => $record->priority->color()),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($record): string => $record->status->color()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->visible(fn (): bool => Route::has('filament.admin.resources.inventory-backorders.view'))
                    ->url(fn ($record): string => route('filament.admin.resources.inventory-backorders.view', $record)),
            ])
            ->emptyStateHeading('No Open Backorders')
            ->emptyStateDescription('All orders are fully stocked.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
