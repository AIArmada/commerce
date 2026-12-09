<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Features\Conditions\Actions\RemoveStoredConditions;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotCondition as CartCondition;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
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
            ->action(static function (CartCondition $record, RemoveStoredConditions $removeConditions): void {
                try {
                    $removed = $removeConditions->removeSnapshotCondition((string) $record->getKey());

                    if (! $removed) {
                        throw new Exception('Condition not found or could not be removed');
                    }

                    Notification::make()
                        ->title('Condition Removed')
                        ->body("The '{$record->name}' condition has been removed.")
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
            ->action(static function ($record, $livewire, RemoveStoredConditions $removeConditions): void {
                try {
                    $cart = self::resolveCartRecord($record, $livewire);

                    $removeConditions->clearAll((string) $cart->getKey());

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
            ->action(static function (array $data, $record, $livewire, RemoveStoredConditions $removeConditions): void {
                try {
                    $cart = self::resolveCartRecord($record, $livewire);

                    $removeConditions->clearByType((string) $cart->getKey(), (string) $data['type']);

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

    private static function resolveCartRecord(mixed $record, mixed $livewire = null): CartSnapshot
    {
        $cart = $record instanceof CartSnapshot ? $record : null;

        if ($cart === null && is_object($livewire) && method_exists($livewire, 'getOwnerRecord')) {
            $ownerRecord = $livewire->getOwnerRecord();
            $cart = $ownerRecord instanceof CartSnapshot ? $ownerRecord : null;
        }

        if (! $cart instanceof CartSnapshot) {
            throw new InvalidArgumentException('Cart actions require a cart snapshot record.');
        }

        if (! CartSnapshot::ownerScopingEnabled()) {
            return $cart;
        }

        /** @var CartSnapshot $validated */
        $validated = OwnerWriteGuard::findOrFailForOwner(
            CartSnapshot::class,
            (string) $cart->getKey(),
            includeGlobal: false,
            message: 'Cart is not accessible in the current owner scope.',
        );

        return $validated;
    }
}
