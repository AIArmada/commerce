<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Inventory\Exceptions\InsufficientInventoryException;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Support\InventoryOwnerScope;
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

final class ShipStockAction
{
    /**
     * Create the ship stock action for a record.
     */
    public static function make(string $name = 'ship_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentGate::allows('updateAny', InventoryLevel::class))
            ->label('Ship Stock')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->modalHeading('Ship Inventory')
            ->modalDescription('Record outgoing stock for an order or shipment.')
            ->form([
                Grid::make(2)
                    ->schema([
                        Select::make('location_id')
                            ->label('Shipping From')
                            ->required()
                            ->searchable()
                            ->getSearchResultsUsing(function (string $search): array {
                                $query = InventoryOwnerScope::forMutation(InventoryLocation::query());
                                LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

                                return $query
                                    ->orderBy('name')
                                    ->limit(50)
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->getOptionLabelUsing(fn (mixed $value): ?string => InventoryOwnerScope::forMutation(InventoryLocation::query())
                                ->whereKey($value)
                                ->value('name')),

                        TextInput::make('quantity')
                            ->label('Quantity to Ship')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->default(1),

                        TextInput::make('order_number')
                            ->label('Order #')
                            ->placeholder('ORD-12345')
                            ->maxLength(50),

                        TextInput::make('customer')
                            ->label('Customer')
                            ->placeholder('Customer name...')
                            ->maxLength(100),

                        TextInput::make('tracking_number')
                            ->label('Tracking #')
                            ->placeholder('Carrier tracking number...')
                            ->maxLength(100),

                        DatePicker::make('shipped_at')
                            ->label('Ship Date')
                            ->default(CarbonImmutable::now())
                            ->required(),
                    ]),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->placeholder('Shipping notes, special instructions, etc...'),
            ])
            ->action(function (Model $record, array $data): void {
                $locationId = (string) $data['location_id'];

                $isAllowed = InventoryOwnerScope::forMutation(InventoryLocation::query())
                    ->whereKey($locationId)
                    ->exists();

                if (! $isAllowed) {
                    Notification::make()
                        ->title('Invalid Location')
                        ->body('This location is not available for the current owner context.')
                        ->danger()
                        ->send();

                    return;
                }

                $reason = null;
                $parts = array_filter([
                    $data['order_number'] ?? null,
                    $data['customer'] ?? null,
                    $data['tracking_number'] ?? null,
                ]);
                if (count($parts) > 0) {
                    $reason = implode(' - ', $parts);
                }

                try {
                    app(InventoryService::class)->ship(
                        model: $record,
                        locationId: $locationId,
                        quantity: (int) $data['quantity'],
                        reason: $reason,
                        note: $data['notes'] ?? null,
                        userId: Auth::id() === null ? null : (string) Auth::id(),
                        occurredAt: isset($data['shipped_at']) ? CarbonImmutable::parse($data['shipped_at']) : null,
                    );

                    Notification::make()
                        ->title('Stock Shipped')
                        ->body("Shipped {$data['quantity']} units successfully.")
                        ->success()
                        ->send();
                } catch (InsufficientInventoryException $e) {
                    Notification::make()
                        ->title('Shipment Failed')
                        ->body('Insufficient stock at this location.')
                        ->danger()
                        ->send();
                }
            });
    }
}
