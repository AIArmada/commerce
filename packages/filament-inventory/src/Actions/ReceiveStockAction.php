<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\LikeSearch;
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

final class ReceiveStockAction
{
    /**
     * Create the receive stock action for a record.
     */
    public static function make(string $name = 'receive_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentGate::allows('updateAny', InventoryLevel::class))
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
                if (isset($data['purchase_order']) || isset($data['supplier'])) {
                    $parts = array_filter([
                        $data['purchase_order'] ?? null,
                        $data['supplier'] ?? null,
                    ]);
                    $reason = implode(' - ', $parts);
                }

                app(InventoryService::class)->receive(
                    model: $record,
                    locationId: $locationId,
                    quantity: (int) $data['quantity'],
                    reason: $reason,
                    note: $data['notes'] ?? null,
                    userId: Auth::id() === null ? null : (string) Auth::id(),
                    occurredAt: isset($data['received_at']) ? CarbonImmutable::parse($data['received_at']) : null,
                );

                Notification::make()
                    ->title('Stock Received')
                    ->body("Received {$data['quantity']} units successfully.")
                    ->success()
                    ->send();
            });
    }
}
