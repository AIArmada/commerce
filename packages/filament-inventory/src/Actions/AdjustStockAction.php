<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class AdjustStockAction
{
    /**
     * Create the adjust stock action for a record.
     */
    public static function make(string $name = 'adjust_stock'): Action
    {
        return Action::make($name)
            ->authorize(fn (): bool => FilamentGate::allows('updateAny', InventoryLevel::class))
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

                $movement = app(InventoryService::class)->adjust(
                    model: $record,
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
