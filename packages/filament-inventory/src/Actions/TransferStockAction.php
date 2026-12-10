<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class TransferStockAction
{
    public static function make(string $name = 'transfer_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentPermission::hasAbility('inventory-level.update'))
            ->label('Transfer Stock')
            ->icon('heroicon-o-arrows-right-left')
            ->color('info')
            ->modalHeading('Transfer Stock Between Locations')
            ->modalDescription('Move inventory from one location to another.')
            ->form([
                Grid::make(2)
                    ->schema([
                        Select::make('from_location_id')
                            ->label('From Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, StockApi $stockApi): array => $stockApi->searchLocations($search))
                            ->getOptionLabelUsing(fn (mixed $value, StockApi $stockApi): ?string => is_string($value) && Str::isUuid($value)
                                ? $stockApi->locationNameForMutation($value)
                                : null)
                            ->live()
                            ->afterStateUpdated(fn (callable $set) => $set('to_location_id', null)),

                        Select::make('to_location_id')
                            ->label('To Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(function (string $search, callable $get, StockApi $stockApi): array {
                                $fromLocationId = $get('from_location_id');

                                return $stockApi->searchLocations(
                                    $search,
                                    is_string($fromLocationId) && Str::isUuid($fromLocationId) ? $fromLocationId : null,
                                );
                            })
                            ->getOptionLabelUsing(fn (mixed $value, StockApi $stockApi): ?string => is_string($value) && Str::isUuid($value)
                                ? $stockApi->locationNameForMutation($value)
                                : null),

                        TextInput::make('quantity')
                            ->label('Quantity to Transfer')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->default(1),
                    ]),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->placeholder('Optional notes for this transfer...'),
            ])
            ->action(function (Model $record, array $data, StockApi $stockApi): void {
                $fromLocationId = $data['from_location_id'] ?? null;
                $toLocationId = $data['to_location_id'] ?? null;

                if (! is_string($fromLocationId) || ! Str::isUuid($fromLocationId) || ! is_string($toLocationId) || ! Str::isUuid($toLocationId)) {
                    Notification::make()->title('Transfer Failed')->body('Invalid location identifiers.')->danger()->send();

                    return;
                }

                $fromLocationId = mb_strtolower($fromLocationId);
                $toLocationId = mb_strtolower($toLocationId);

                if ($fromLocationId === $toLocationId) {
                    Notification::make()
                        ->title('Transfer Failed')
                        ->body('From and To locations must be different.')
                        ->danger()
                        ->send();

                    return;
                }

                if (InventoryOwnerScope::isEnabled()) {
                    $allowedLocationCount = $stockApi->countWritableLocations([$fromLocationId, $toLocationId]);

                    if ($allowedLocationCount !== 2) {
                        Notification::make()
                            ->title('Transfer Failed')
                            ->body('One or both locations are not available for the current owner context.')
                            ->danger()
                            ->send();

                        return;
                    }
                }

                try {
                    $stockApi->transferStock(
                        inventoryableType: $record->getMorphClass(),
                        inventoryableId: (string) $record->getKey(),
                        fromLocationId: $fromLocationId,
                        toLocationId: $toLocationId,
                        quantity: (int) $data['quantity'],
                        note: $data['notes'] ?? null,
                        userId: filament()->auth()->id() === null ? null : (string) filament()->auth()->id(),
                    );

                    $fromLocationName = $stockApi->locationNameForMutation($fromLocationId);
                    $toLocationName = $stockApi->locationNameForMutation($toLocationId);

                    Notification::make()
                        ->title('Stock Transferred')
                        ->body("Transferred {$data['quantity']} units from {$fromLocationName} to {$toLocationName}.")
                        ->success()
                        ->send();
                } catch (InvalidArgumentException $e) {
                    Notification::make()
                        ->title('Transfer Failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }
}
