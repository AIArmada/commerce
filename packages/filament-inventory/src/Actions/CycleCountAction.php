<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final readonly class CycleCountAction
{
    public static function make(string $name = 'cycle_count'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentPermission::hasAbility('inventory-level.update'))
            ->label('Cycle Count')
            ->icon('heroicon-o-clipboard-document-check')
            ->color('gray')
            ->modalHeading('Perform Cycle Count')
            ->modalDescription('Verify inventory quantity at a specific location.')
            ->form([
                Grid::make(2)
                    ->schema([
                        Select::make('location_id')
                            ->label('Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, StockApi $stockApi): array => $stockApi->searchLocations($search))
                            ->getOptionLabelUsing(fn (mixed $value, StockApi $stockApi): ?string => $stockApi->locationNameForMutation(is_scalar($value) ? (string) $value : null))
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, Model $record, StockApi $stockApi): void {
                                if ($state === null) {
                                    return;
                                }

                                $isAllowed = $stockApi->locationExistsForMutation((string) $state);

                                if (! $isAllowed) {
                                    $set('system_quantity', 0);

                                    return;
                                }

                                $set('system_quantity', $stockApi->onHandQuantity(
                                    $record->getMorphClass(),
                                    (string) $record->getKey(),
                                    (string) $state,
                                ));
                            }),

                        TextInput::make('system_quantity')
                            ->label('System Quantity')
                            ->disabled()
                            ->default(0),

                        TextInput::make('counted_quantity')
                            ->label('Counted Quantity')
                            ->integer()
                            ->required()
                            ->minValue(0)
                            ->autofocus(),

                        TextInput::make('counter')
                            ->label('Counted By')
                            ->placeholder('Name of person counting...')
                            ->maxLength(100),
                    ]),
            ])
            ->action(function (Model $record, array $data, StockApi $stockApi): void {
                $locationId = $data['location_id'];

                $isAllowed = $stockApi->locationExistsForMutation((string) $locationId);

                if (! $isAllowed) {
                    Notification::make()
                        ->title('Invalid Location')
                        ->body('This location is not available for the current owner context.')
                        ->danger()
                        ->send();

                    return;
                }

                $countedQuantity = (int) $data['counted_quantity'];
                $counter = isset($data['counter']) ? (string) $data['counter'] : null;

                $movement = $stockApi->adjustStock(
                    inventoryableType: $record->getMorphClass(),
                    inventoryableId: (string) $record->getKey(),
                    locationId: (string) $locationId,
                    newQuantity: $countedQuantity,
                    reason: 'cycle_count',
                    note: $counter !== null && $counter !== '' ? "Counted by {$counter}" : null,
                    userId: Auth::id() === null ? null : (string) Auth::id(),
                );

                $systemQuantity = $movement->quantityBefore;
                $variance = $countedQuantity - $systemQuantity;

                if ($variance === 0) {
                    Notification::make()
                        ->title('Count Verified')
                        ->body('System quantity matches counted quantity. No adjustment needed.')
                        ->success()
                        ->send();

                    return;
                }

                $varianceText = $variance > 0 ? "+{$variance}" : (string) $variance;

                Notification::make()
                    ->title('Count Completed')
                    ->body("Adjusted quantity from {$systemQuantity} to {$countedQuantity} (variance: {$varianceText}).")
                    ->warning()
                    ->send();
            });
    }
}
