<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotConditionLookup;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class RemoveConditionAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? self::getDefaultName())
            ->label('Remove')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Remove Condition')
            ->modalDescription('Are you sure you want to remove this condition from the cart?')
            ->modalSubmitActionLabel('Remove Condition')
            ->action(static function (Model $record, ConditionsApi $conditions): void {
                try {
                    $removed = $conditions->removeSnapshotCondition((string) $record->getKey());

                    if (! $removed) {
                        throw new Exception('Condition not found or could not be removed');
                    }

                    Notification::make()
                        ->title('Condition Removed')
                        ->body("The '" . (string) $record->getAttribute('name') . "' condition has been removed.")
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Remove Condition')
                        ->body('An error occurred while removing the condition: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function getDefaultName(): string
    {
        return 'removeCondition';
    }

    public static function makeClearAll(): Action
    {
        return self::make('clearAllConditions')
            ->label('Clear All Conditions')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Clear All Conditions')
            ->modalDescription('Are you sure you want to remove all conditions from this cart? This action cannot be undone.')
            ->modalSubmitActionLabel('Clear All Conditions')
            ->action(static function ($record, $livewire, ConditionsApi $conditions, SnapshotConditionLookup $snapshots): void {
                try {
                    $snapshotId = self::resolveCartSnapshotId($record, $snapshots, $livewire);

                    $conditions->clearSnapshotConditions($snapshotId);

                    Notification::make()
                        ->title('All Conditions Cleared')
                        ->body('All conditions have been removed from the cart.')
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Clear Conditions')
                        ->body('An error occurred while clearing conditions: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function makeClearByType(): Action
    {
        return self::make('clearConditionsByType')
            ->label('Clear by Type')
            ->icon(Heroicon::OutlinedFunnel)
            ->color('warning')
            ->modalHeading('Clear Conditions by Type')
            ->modalDescription('Select the type of conditions to remove from this cart.')
            ->schema([
                Select::make('type')
                    ->label('Condition Type')
                    ->options([
                        'discount' => 'Discounts',
                        'tax' => 'Taxes',
                        'fee' => 'Fees',
                        'shipping' => 'Shipping',
                        'surcharge' => 'Surcharges',
                        'credit' => 'Credits',
                        'adjustment' => 'Adjustments',
                    ])
                    ->required()
                    ->native(false)
                    ->helperText('All conditions of this type will be removed'),
            ])
            ->action(static function (array $data, $record, $livewire, ConditionsApi $conditions, SnapshotConditionLookup $snapshots): void {
                try {
                    $snapshotId = self::resolveCartSnapshotId($record, $snapshots, $livewire);

                    $conditions->clearSnapshotConditionsByType($snapshotId, (string) $data['type']);

                    Notification::make()
                        ->title('Conditions Cleared')
                        ->body("All '{$data['type']}' conditions have been removed from the cart.")
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Clear Conditions')
                        ->body('An error occurred while clearing conditions: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    private static function resolveCartSnapshotId(mixed $record, SnapshotConditionLookup $snapshots, mixed $livewire = null): string
    {
        $cart = $record instanceof Model ? $record : null;

        if ($cart === null && is_object($livewire) && method_exists($livewire, 'getOwnerRecord')) {
            $ownerRecord = $livewire->getOwnerRecord();
            $cart = $ownerRecord instanceof Model ? $ownerRecord : null;
        }

        if (! $cart instanceof Model) {
            throw new InvalidArgumentException('Cart actions require a cart snapshot record.');
        }

        $snapshotId = (string) $cart->getKey();
        $snapshots->requireOwnedSnapshot($snapshotId);

        return $snapshotId;
    }
}
