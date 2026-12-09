<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final readonly class CycleCountAction
{
    /**
     * Create the cycle count action for a record.
     */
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
                                ->value('name'))
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, Model $record): void {
                                if ($state === null) {
                                    return;
                                }

                                $isAllowed = InventoryOwnerScope::forMutation(InventoryLocation::query())
                                    ->whereKey($state)
                                    ->exists();

                                if (! $isAllowed) {
                                    $set('system_quantity', 0);

                                    return;
                                }

                                $stockLevel = InventoryOwnerScope::forMutation(InventoryLevel::query())
                                    ->where('inventoryable_type', $record->getMorphClass())
                                    ->where('inventoryable_id', $record->getKey())
                                    ->where('location_id', $state)
                                    ->first();

                                $set('system_quantity', $stockLevel->quantity_on_hand ?? 0);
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
            ->action(function (Model $record, array $data): void {
                $locationId = $data['location_id'];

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

                $countedQuantity = (int) $data['counted_quantity'];
                $counter = isset($data['counter']) ? (string) $data['counter'] : null;

                $movement = app(InventoryService::class)->adjust(
                    model: $record,
                    locationId: $locationId,
                    newQuantity: $countedQuantity,
                    reason: 'cycle_count',
                    note: $counter !== null && $counter !== '' ? "Counted by {$counter}" : null,
                    userId: Auth::id() === null ? null : (string) Auth::id(),
                );

                $systemQuantity = (int) $movement->quantity_before;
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
