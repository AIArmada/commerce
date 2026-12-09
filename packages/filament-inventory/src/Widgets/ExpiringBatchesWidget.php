<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Widgets;

use AIArmada\FilamentInventory\Resources\InventoryBatchResource;
use AIArmada\Inventory\Enums\BatchStatus;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

final class ExpiringBatchesWidget extends TableWidget
{
    protected static ?int $sort = 30;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $heading = 'Expiring Batches';

    public static function canView(): bool
    {
        return config('filament-inventory.features.expiring_batches_widget', true)
            && InventoryBatchResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        $model = InventoryBatchResource::getModel();
        $days = (int) config('filament-inventory.tables.expiry_warning_days', 30);
        $now = CarbonImmutable::now();

        $query = InventoryOwnerScope::applyToLocationQuery(
            $model::query()
                ->where('status', BatchStatus::Active->value)
                ->where(function (Builder $query): void {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', CarbonImmutable::now());
                })
                ->whereRaw('(quantity_on_hand - quantity_reserved) > 0')
                ->whereNotNull('expires_at')
                ->where('expires_at', '>', $now)
                ->where('expires_at', '<=', $now->addDays($days))
                ->with(['location'])
                ->orderBy('expires_at')
        );

        return $table
            ->query($query)
            ->defaultPaginationPageOption(10)
            ->columns([
                TextColumn::make('batch_number')
                    ->label('Batch')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('inventoryable_type')
                    ->label('Product Type')
                    ->formatStateUsing(fn (string $state): string => class_basename($state))
                    ->toggleable(),

                TextColumn::make('location.name')
                    ->label('Location')
                    ->placeholder('No location'),

                TextColumn::make('available')
                    ->label('Available')
                    ->numeric()
                    ->alignEnd(),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->date()
                    ->sortable()
                    ->color(fn ($record): string => match (true) {
                        $record->is_expired => 'danger',
                        ($record->days_until_expiry ?? 999) <= 7 => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('days_until_expiry')
                    ->label('Days Left')
                    ->state(
                        fn ($record): string => $record->is_expired
                        ? 'Expired'
                        : ($record->days_until_expiry ?? 0) . ' days'
                    )
                    ->badge()
                    ->color(fn ($record): string => match (true) {
                        $record->is_expired => 'danger',
                        ($record->days_until_expiry ?? 999) <= 7 => 'warning',
                        ($record->days_until_expiry ?? 999) <= 14 => 'info',
                        default => 'success',
                    }),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($record): string => $record->getStatusEnum()->color()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->visible(fn (): bool => Route::has('filament.admin.resources.inventory-batches.view'))
                    ->url(fn ($record): string => route('filament.admin.resources.inventory-batches.view', $record)),
            ])
            ->emptyStateHeading('No Expiring Batches')
            ->emptyStateDescription('No batches are expiring within the warning period.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
