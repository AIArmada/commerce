<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Features\Conditions\Actions\ApplyStoredCondition;
use AIArmada\Cart\Features\Conditions\Models\Condition;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ApplyConditionAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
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
                    ->getSearchResultsUsing(fn (string $search): array => self::searchConditionOptions($search, forItems: false))
                    ->getOptionLabelUsing(fn ($value): ?string => self::resolveConditionLabel($value))
                    ->required()
                    ->searchable()
                    ->helperText('Search available conditions'),

                TextInput::make('custom_name')
                    ->label('Custom Name (Optional)')
                    ->placeholder('Leave empty to use condition name')
                    ->helperText('Override the default condition name if needed'),
            ])
            ->action(function (array $data, $record, $livewire): void {
                $customName = ! empty($data['custom_name']) ? $data['custom_name'] : null;

                try {
                    $cart = self::resolveCartRecord($record, $livewire);
                    $action = app(ApplyStoredCondition::class);
                    $condition = $action->apply((string) $cart->getKey(), (string) $data['condition_id'], $customName);

                    Notification::make()
                        ->title('Condition Applied')
                        ->body("The '{$condition->getName()}' condition has been applied to the cart.")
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

    /**
     * Create action for applying condition to specific cart item
     */
    public static function makeForItem(): static
    {
        return self::make('applyItemCondition')
            ->label('Apply Item Condition')
            ->modalHeading('Apply Condition to Item')
            ->modalDescription('Select a condition to apply to this specific item.')
            ->schema([
                Select::make('condition_id')
                    ->label('Condition')
                    ->placeholder('Search conditions...')
                    ->getSearchResultsUsing(fn (string $search): array => self::searchConditionOptions($search, forItems: true))
                    ->getOptionLabelUsing(fn ($value): ?string => self::resolveConditionLabel($value, forItems: true))
                    ->required()
                    ->searchable()
                    ->helperText('Only item-level conditions are shown'),

                TextInput::make('custom_name')
                    ->label('Custom Name (Optional)')
                    ->placeholder('Leave empty to use condition name')
                    ->helperText('Override the default condition name if needed'),
            ])
            ->action(function (array $data, $record): void {
                $customName = ! empty($data['custom_name']) ? $data['custom_name'] : null;

                try {
                    $cart = self::resolveCartRecord($record->cart ?? null);
                    $action = app(ApplyStoredCondition::class);
                    $condition = $action->applyToItem((string) $cart->getKey(), $record->item_id, (string) $data['condition_id'], $customName);

                    Notification::make()
                        ->title('Item Condition Applied')
                        ->body("The '{$condition->getName()}' condition has been applied to the item.")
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

    /**
     * Search active conditions for the async modal select, bounded to one page.
     *
     * @return array<string, string>
     */
    private static function searchConditionOptions(string $search, bool $forItems): array
    {
        $needle = LikeSearch::contains(mb_trim($search));

        return self::getScopedConditionQuery($forItems)
            ->where(function (Builder $query) use ($needle): void {
                LikeSearch::whereLike($query, 'name', $needle);
                LikeSearch::orWhereLike($query, 'display_name', $needle);
            })
            ->orderBy('type')
            ->orderBy('name')
            ->limit(50)
            ->pluck('display_name', 'id')
            ->all();
    }

    private static function resolveConditionLabel(mixed $value, bool $forItems = false): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $condition = self::getScopedConditionQuery($forItems)->find($value);

        if (! $condition instanceof Condition) {
            return null;
        }

        $label = $condition->getAttribute('display_name') ?? $condition->getAttribute('name');

        return is_string($label) ? $label : null;
    }

    /**
     * @return Builder<Condition>
     */
    private static function getScopedConditionQuery(bool $forItems): Builder
    {
        $query = Condition::query()->active();

        if ($forItems) {
            $query
                ->forItems()
                ->where('is_dynamic', false);
        }

        if (! Condition::ownerScopingEnabled()) {
            return $query;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            Condition::class . ' requires an owner context or explicit global context.',
        );

        if ($owner === null) {
            return $query->globalOnly();
        }

        return $query->forOwner($owner, OwnerScopeConfigFactory::fromConfig('cart.owner')->includeGlobal);
    }

    /**
     * Create action for creating and applying custom condition
     */
    public static function makeCustom(): static
    {
        return static::make('applyCustomCondition')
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
                    ->options(self::ruleOptions())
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
                    ->hint(static fn (): string => 'Available keys: ' . self::ruleOptionsHint())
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
            ->action(function (array $data, $record, $livewire): void {
                try {
                    $cart = self::resolveCartRecord($record, $livewire);
                    $action = app(ApplyStoredCondition::class);
                    $condition = $action->applyCustom((string) $cart->getKey(), $data);

                    Notification::make()
                        ->title('Custom Condition Applied')
                        ->body("The '{$condition->getName()}' condition has been applied to the cart.")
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
    private static function ruleOptions(): array
    {
        $factory = app(RulesFactoryInterface::class);

        return collect($factory->getAvailableKeys())
            ->mapWithKeys(static fn (string $key): array => [
                $key => Str::headline(str_replace('-', ' ', $key)),
            ])
            ->all();
    }

    private static function ruleOptionsHint(): string
    {
        return collect(self::ruleOptions())->keys()->implode(', ');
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
