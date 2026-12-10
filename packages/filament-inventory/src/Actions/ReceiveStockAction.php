<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final readonly class ReceiveStockAction
{
    public static function make(string $name = 'receive_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentPermission::hasAbility('inventory-level.update'))
            ->label('Receive Stock')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('success')
            ->modalHeading('Receive Inventory')
            ->modalDescription('Record incoming stock from a supplier or other source.')
            ->form([
                Grid::make(2)
                    ->schema([
                        Select::make('location_id')
                            ->label('Receiving Location')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search, StockApi $stockApi): array => $stockApi->searchLocations($search))
                            ->getOptionLabelUsing(fn (mixed $value, StockApi $stockApi): ?string => $stockApi->locationNameForMutation(is_scalar($value) ? (string) $value : null)),

                        TextInput::make('quantity')
                            ->label('Quantity Received')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->default(1),

                        TextInput::make('purchase_order')
                            ->label('Purchase Order #')
                            ->placeholder('PO-12345')
                            ->maxLength(50),

                        TextInput::make('supplier')
                            ->label('Supplier')
                            ->placeholder('Supplier name...')
                            ->maxLength(100),

                        DatePicker::make('received_at')
                            ->label('Received Date')
                            ->default(CarbonImmutable::now())
                            ->required(),
                    ]),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->placeholder('Quality notes, inspection results, etc...'),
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

                $reason = null;
                if (isset($data['purchase_order']) || isset($data['supplier'])) {
                    $parts = array_filter([
                        $data['purchase_order'] ?? null,
                        $data['supplier'] ?? null,
                    ]);
                    $reason = implode(' - ', $parts);
                }

                $stockApi->receiveStock(
                    inventoryableType: $record->getMorphClass(),
                    inventoryableId: (string) $record->getKey(),
                    locationId: $locationId,
                    quantity: (int) $data['quantity'],
                    reason: $reason,
                    note: $data['notes'] ?? null,
                    userId: Auth::id() === null ? null : (string) Auth::id(),
                    occurredAt: isset($data['received_at']) ? CarbonImmutable::parse($data['received_at'])->toIso8601String() : null,
                );

                Notification::make()
                    ->title('Stock Received')
                    ->body("Received {$data['quantity']} units successfully.")
                    ->success()
                    ->send();
            });
    }
}
