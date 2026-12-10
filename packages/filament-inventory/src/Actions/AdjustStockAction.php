<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final readonly class AdjustStockAction
{
    public static function make(string $name = 'adjust_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentPermission::hasAbility('inventory-level.update'))
            ->label('Adjust Stock')
            ->icon('heroicon-o-adjustments-horizontal')
            ->color('warning')
            ->modalHeading('Adjust Stock Level')
            ->modalDescription('Make an inventory adjustment for this item.')
            ->form([
                Grid::make(2)
                    ->schema([
                        Select::make('location_id')
                            ->label('Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, StockApi $stockApi): array => $stockApi->searchLocations($search))
                            ->getOptionLabelUsing(fn (mixed $value, StockApi $stockApi): ?string => $stockApi->locationNameForMutation(is_scalar($value) ? (string) $value : null)),

                        TextInput::make('new_quantity')
                            ->label('New Quantity')
                            ->integer()
                            ->required()
                            ->minValue(0)
                            ->helperText('The quantity to set the stock level to'),

                        Select::make('reason')
                            ->label('Reason')
                            ->options([
                                'cycle_count' => 'Cycle Count',
                                'damaged' => 'Damaged',
                                'expired' => 'Expired',
                                'lost' => 'Lost',
                                'found' => 'Found',
                                'correction' => 'Correction',
                                'initial_stock' => 'Initial Stock',
                                'other' => 'Other',
                            ])
                            ->required()
                            ->default('correction'),
                    ]),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->placeholder('Optional notes for this adjustment...'),
            ])
            ->action(function (Model $record, array $data, StockApi $stockApi): void {
                $locationId = (string) $data['location_id'];

                $isAllowed = $stockApi->locationExistsForMutation($locationId);

                if (! $isAllowed) {
                    Notification::make()
                        ->title('Invalid Location')
                        ->body('This location is not available for the current owner context.')
                        ->danger()
                        ->send();

                    return;
                }

                $movement = $stockApi->adjustStock(
                    inventoryableType: $record->getMorphClass(),
                    inventoryableId: (string) $record->getKey(),
                    locationId: $locationId,
                    newQuantity: (int) $data['new_quantity'],
                    reason: $data['reason'],
                    note: $data['notes'] ?? null,
                    userId: Auth::id() === null ? null : (string) Auth::id(),
                );

                Notification::make()
                    ->title('Stock Adjusted')
                    ->body("Stock level adjusted. Movement ID: {$movement->id}")
                    ->success()
                    ->send();
            });
    }
}
