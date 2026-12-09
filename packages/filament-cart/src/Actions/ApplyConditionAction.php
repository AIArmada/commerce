<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Features\Conditions\Api\ConditionsApi;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotConditionLookup;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ApplyConditionAction
{
    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? self::getDefaultName())
            ->label('Apply Condition')
            ->icon(Heroicon::OutlinedTag)
            ->color('primary')
            ->modalHeading('Apply Condition to Cart')
            ->modalDescription('Select a condition to apply to this cart.')
            ->modalSubmitActionLabel('Apply Condition')
            ->schema([
                Select::make('condition_id')
                    ->label('Condition')
                    ->placeholder('Search conditions...')
                    ->getSearchResultsUsing(static fn (string $search, ConditionsApi $conditions): array => $conditions->searchConditionOptions($search, forItems: false))
                    ->getOptionLabelUsing(static fn ($value, ConditionsApi $conditions): ?string => is_string($value) || is_int($value) ? $conditions->conditionLabel($value) : null)
                    ->required()
                    ->searchable()
                    ->helperText('Search available conditions'),

                TextInput::make('custom_name')
                    ->label('Custom Name (Optional)')
                    ->placeholder('Leave empty to use condition name')
                    ->helperText('Override the default condition name if needed'),
            ])
            ->action(static function (array $data, $record, $livewire, ConditionsApi $conditions, SnapshotConditionLookup $snapshots): void {
                $customName = ! empty($data['custom_name']) ? $data['custom_name'] : null;

                try {
                    $snapshotId = self::resolveCartSnapshotId($record, $snapshots, $livewire);
                    $conditionName = $conditions->applyCondition($snapshotId, (string) $data['condition_id'], $customName);

                    Notification::make()
                        ->title('Condition Applied')
                        ->body("The '{$conditionName}' condition has been applied to the cart.")
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Apply Condition')
                        ->body('An error occurred while applying the condition: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function getDefaultName(): string
    {
        return 'applyCondition';
    }

    public static function makeForItem(): Action
    {
        return self::make('applyItemCondition')
            ->label('Apply Item Condition')
            ->modalHeading('Apply Condition to Item')
            ->modalDescription('Select a condition to apply to this specific item.')
            ->schema([
                Select::make('condition_id')
                    ->label('Condition')
                    ->placeholder('Search conditions...')
                    ->getSearchResultsUsing(static fn (string $search, ConditionsApi $conditions): array => $conditions->searchConditionOptions($search, forItems: true))
                    ->getOptionLabelUsing(static fn ($value, ConditionsApi $conditions): ?string => is_string($value) || is_int($value) ? $conditions->conditionLabel($value, forItems: true) : null)
                    ->required()
                    ->searchable()
                    ->helperText('Only item-level conditions are shown'),

                TextInput::make('custom_name')
                    ->label('Custom Name (Optional)')
                    ->placeholder('Leave empty to use condition name')
                    ->helperText('Override the default condition name if needed'),
            ])
            ->action(static function (array $data, Model $record, ConditionsApi $conditions, SnapshotConditionLookup $snapshots): void {
                $customName = ! empty($data['custom_name']) ? $data['custom_name'] : null;

                try {
                    $cart = $record->getRelationValue('cart');
                    $snapshotId = self::resolveCartSnapshotId($cart, $snapshots);
                    $itemId = $record->getAttribute('item_id');
                    $conditionName = $conditions->applyConditionToItem($snapshotId, (string) $itemId, (string) $data['condition_id'], $customName);

                    Notification::make()
                        ->title('Item Condition Applied')
                        ->body("The '{$conditionName}' condition has been applied to the item.")
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Apply Item Condition')
                        ->body('An error occurred while applying the condition: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function makeCustom(): Action
    {
        return self::make('applyCustomCondition')
            ->label('Add Custom Condition')
            ->icon(Heroicon::OutlinedPlus)
            ->color('success')
            ->modalHeading('Add Custom Condition')
            ->modalDescription('Create and apply a custom condition without using a saved definition.')
            ->schema([
                TextInput::make('name')
                    ->label('Condition Name')
                    ->required()
                    ->placeholder('e.g., Special Discount')
                    ->helperText('A unique name for this condition'),

                Select::make('type')
                    ->label('Condition Type')
                    ->options([
                        'discount' => 'Discount',
                        'fee' => 'Fee',
                        'tax' => 'Tax',
                        'shipping' => 'Shipping',
                        'surcharge' => 'Surcharge',
                        'credit' => 'Credit',
                        'adjustment' => 'Adjustment',
                    ])
                    ->required()
                    ->native(false)
                    ->helperText('The type of condition'),

                Select::make('target')
                    ->label('Apply To')
                    ->options([
                        'cart@cart_subtotal/aggregate' => 'Cart Subtotal',
                        'cart@grand_total/aggregate' => 'Cart Total',
                    ])
                    ->required()
                    ->native(false)
                    ->helperText('What this condition should be applied to'),

                TextInput::make('value')
                    ->label('Value')
                    ->required()
                    ->placeholder('e.g., 20%, +15.00, -10')
                    ->helperText('Use % for percentage, +/- for fixed amounts')
                    ->rules([
                        'regex:/^[+\-]?(\d+\.?\d*\%?|\d*\.\d+\%?)$/',
                    ])
                    ->validationMessages([
                        'regex' => 'Value must be a number with optional +/- and % (e.g., 20%, +15.00, -10)',
                    ]),

                TextInput::make('order')
                    ->label('Application Order')
                    ->numeric()
                    ->default(0)
                    ->helperText('Order in which conditions are applied (lower = first)'),

                Toggle::make('is_dynamic')
                    ->label('Dynamic Condition')
                    ->helperText('Enable if this condition should auto-apply/remove based on rules')
                    ->live()
                    ->default(false),

                Select::make('dynamic_rules.factory_keys')
                    ->label('Dynamic Rule Keys')
                    ->options(static fn (RulesFactoryInterface $factory): array => self::ruleOptions($factory))
                    ->helperText('Select the built-in rule factories that should govern this condition.')
                    ->placeholder('Select rule keys')
                    ->multiple()
                    ->searchable()
                    ->visible(fn ($get) => $get('is_dynamic'))
                    ->default([]),

                KeyValue::make('dynamic_rules.context')
                    ->label('Rule Context Values')
                    ->keyLabel('Parameter')
                    ->valueLabel('Value')
                    ->helperText('Provide context values for the selected rules. Use JSON or comma-separated lists for multiple values.')
                    ->addActionLabel('Add Context Value')
                    ->columnSpanFull()
                    ->keyPlaceholder('e.g., min, amount, ids')
                    ->valuePlaceholder('e.g., 3 or ["VIP","GOLD"]')
                    ->hint(static fn (RulesFactoryInterface $factory): string => 'Available keys: ' . self::ruleOptionsHint($factory))
                    ->hintIcon('heroicon-m-information-circle')
                    ->reorderable(false)
                    ->default([])
                    ->visible(fn ($get) => $get('is_dynamic'))
                    ->dehydrated(fn ($get): bool => $get('is_dynamic') && ! empty($get('dynamic_rules.factory_keys'))),

                KeyValue::make('attributes')
                    ->label('Custom Attributes')
                    ->keyLabel('Key')
                    ->valueLabel('Value')
                    ->helperText('Additional attributes for this condition')
                    ->default([]),
            ])
            ->action(static function (array $data, $record, $livewire, ConditionsApi $conditions, SnapshotConditionLookup $snapshots): void {
                try {
                    $snapshotId = self::resolveCartSnapshotId($record, $snapshots, $livewire);
                    $conditionName = $conditions->applyCustomCondition($snapshotId, $data);

                    Notification::make()
                        ->title('Custom Condition Applied')
                        ->body("The '{$conditionName}' condition has been applied to the cart.")
                        ->success()
                        ->send();

                } catch (Exception $e) {
                    Notification::make()
                        ->title('Failed to Apply Custom Condition')
                        ->body('An error occurred while applying the condition: ' . $e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @return array<string, string>
     */
    private static function ruleOptions(RulesFactoryInterface $factory): array
    {
        return collect($factory->getAvailableKeys())
            ->mapWithKeys(static fn (string $key): array => [
                $key => Str::headline(str_replace('-', ' ', $key)),
            ])
            ->all();
    }

    private static function ruleOptionsHint(RulesFactoryInterface $factory): string
    {
        return collect(self::ruleOptions($factory))->keys()->implode(', ');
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
