<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\Schemas;

use AIArmada\Affiliates\Features\Identity\Api\AffiliateReferenceReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\FilamentVouchers\Support\ConditionTargetPreset;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\FilamentVouchers\Support\OwnerTypeRegistry;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\Rules\Unique;
use InvalidArgumentException;

final class VoucherForm
{
    /**
     * Maximum display value for the voucher amount field: percentages are
     * capped at 100, other types are unbounded.
     */
    public static function maxValueForType(?string $type): ?int
    {
        return $type === VoucherType::Percentage->value ? 100 : null;
    }

    /**
     * Normalize a repeater upline value without truncating fractional
     * percentages.
     */
    public static function normalizeUplineValue(mixed $state, ?string $type): mixed
    {
        if ($state === null || $state === '') {
            return null;
        }

        if ($type === 'fixed') {
            return MoneyHelper::displayToCents((string) $state);
        }

        return is_numeric($state) ? $state + 0 : $state;
    }

    public static function configure(Schema $schema): Schema
    {
        $currencyOptions = [
            'MYR' => 'MYR',
            'USD' => 'USD',
            'SGD' => 'SGD',
            'IDR' => 'IDR',
        ];

        $defaultCurrency = mb_strtoupper((string) config('filament-vouchers.default_currency', 'MYR'));
        $currencyOptions[$defaultCurrency] = $defaultCurrency;
        $ownerRegistry = app(OwnerTypeRegistry::class);

        $sections = [
            Section::make('Voucher Details')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextInput::make('code')
                                ->label('Code')
                                ->required()
                                ->maxLength(64)
                                ->alphaDash()
                                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, Voucher::class))
                                ->helperText('Alphanumeric voucher code shown to customers')
                                ->afterStateUpdated(static function (?string $state, Set $set): void {
                                    if ($state !== null) {
                                        $set('code', mb_strtoupper($state));
                                    }
                                }),

                            TextInput::make('name')
                                ->label('Name')
                                ->required()
                                ->maxLength(120)
                                ->helperText('Internal friendly name for this voucher'),
                        ]),

                    Textarea::make('description')
                        ->label('Description')
                        ->rows(3)
                        ->helperText('Optional copy shown in customer-facing surfaces'),

                    Grid::make(3)
                        ->schema([
                            Select::make('type')
                                ->label('Type')
                                ->required()
                                ->options(
                                    static fn (): array => collect(VoucherType::cases())
                                        ->mapWithKeys(static fn (VoucherType $type): array => [$type->value => $type->label()])
                                        ->toArray()
                                ),

                            TextInput::make('value')
                                ->label('Value')
                                ->numeric()
                                ->minValue(0.01)
                                ->maxValue(static fn (Get $get): ?int => self::maxValueForType($get('type')))
                                ->required()
                                ->helperText('Percentage for percentage vouchers, fixed amount for other types')
                                ->suffix(fn (Get $get): string => $get('type') === VoucherType::Percentage->value ? '%' : $get('currency') ?? $defaultCurrency)
                                ->live()
                                ->formatStateUsing(
                                    fn (?int $state, Get $get): ?string => $state !== null
                                    ? $get('type') === VoucherType::Percentage->value
                                        ? MoneyHelper::basisPointsToDisplay($state)
                                        : MoneyHelper::centsToDisplay($state)
                                    : null
                                )
                                ->dehydrateStateUsing(
                                    fn (?string $state, Get $get): ?int => $state !== null && $state !== ''
                                    ? $get('type') === VoucherType::Percentage->value
                                        ? MoneyHelper::displayToBasisPoints($state)
                                        : MoneyHelper::displayToCents($state)
                                    : null
                                ),

                            Select::make('currency')
                                ->label('Currency')
                                ->required()
                                ->options($currencyOptions)
                                ->default($defaultCurrency),
                        ]),
                ]),

            Section::make('Condition Targeting')
                ->description('Control which portion of the cart this voucher adjusts.')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            Select::make('condition_target_preset')
                                ->label('Preset')
                                ->options(ConditionTargetPreset::options())
                                ->default(ConditionTargetPreset::default()->value)
                                ->live()
                                ->afterStateHydrated(static function (?string $state, Set $set): void {
                                    if ($state === null) {
                                        $set('condition_target_preset', ConditionTargetPreset::default()->value);
                                        $set('condition_target_dsl', ConditionTargetPreset::default()->dsl());

                                        return;
                                    }
                                })
                                ->afterStateUpdated(static function (?string $state, Set $set): void {
                                    $preset = $state !== null ? ConditionTargetPreset::tryFrom($state) : null;

                                    if ($preset === null || $preset === ConditionTargetPreset::Custom) {
                                        return;
                                    }

                                    $dsl = $preset->dsl();

                                    if ($dsl !== null) {
                                        $set('condition_target_dsl', $dsl);
                                    }
                                }),

                            TextInput::make('condition_target_dsl')
                                ->label('Custom target DSL')
                                ->default(fn (): ?string => ConditionTargetPreset::default()->dsl())
                                ->placeholder('cart@cart_subtotal/aggregate')
                                ->helperText('Shown only for custom targets. Example: cart@cart_subtotal/aggregate.')
                                ->visible(fn (Get $get): bool => $get('condition_target_preset') === ConditionTargetPreset::Custom->value)
                                ->required(fn (Get $get): bool => $get('condition_target_preset') === ConditionTargetPreset::Custom->value)
                                ->dehydrated(fn (Get $get): bool => $get('condition_target_preset') === ConditionTargetPreset::Custom->value)
                                ->columnSpan(2)
                                ->extraInputAttributes(['spellcheck' => 'false']),
                        ])
                        ->columnSpanFull(),
                ])
                ->collapsible(),

            Section::make('Usage Rules')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextInput::make('min_cart_value')
                                ->label('Minimum Cart Value')
                                ->numeric()
                                ->helperText('Optional minimum subtotal required to redeem')
                                ->suffix($defaultCurrency)
                                ->formatStateUsing(
                                    fn (?int $state): ?string => MoneyHelper::centsToDisplay($state)
                                )
                                ->dehydrateStateUsing(
                                    fn (?string $state): ?int => $state !== null && $state !== ''
                                    ? MoneyHelper::displayToCents($state)
                                    : null
                                ),

                            TextInput::make('max_discount')
                                ->label('Max Discount')
                                ->numeric()
                                ->helperText('Cap the total discount for percentage vouchers')
                                ->suffix(fn (Get $get): string => $get('currency') ?? $defaultCurrency)
                                ->formatStateUsing(
                                    fn (?int $state): ?string => MoneyHelper::centsToDisplay($state)
                                )
                                ->dehydrateStateUsing(
                                    fn (?string $state): ?int => $state !== null && $state !== ''
                                    ? MoneyHelper::displayToCents($state)
                                    : null
                                ),

                            Toggle::make('allows_manual_redemption')
                                ->label('Manual Redemption')
                                ->helperText('Allow staff to redeem this voucher through point-of-sale flows')
                                ->inline(false),
                        ]),

                    Grid::make(2)
                        ->schema([
                            TextInput::make('usage_limit')
                                ->label('Global Usage Limit')
                                ->numeric()
                                ->minValue(1)
                                ->helperText('Leave empty for unlimited global redemptions'),

                            TextInput::make('usage_limit_per_user')
                                ->label('Per User Limit')
                                ->numeric()
                                ->minValue(1)
                                ->helperText('Leave empty to allow unlimited redemptions per user'),
                        ]),
                ]),

            Section::make('Scheduling & Status')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            DateTimePicker::make('starts_at')
                                ->label('Starts At')
                                ->seconds(false),

                            DateTimePicker::make('expires_at')
                                ->label('Expires At')
                                ->seconds(false),

                            Select::make('status')
                                ->label('Status')
                                ->options(static fn (): array => VoucherStatus::options())
                                ->default(VoucherStatus::normalize(Active::class))
                                ->required(),
                        ]),
                ]),

            // Product / category applicability is not persisted in the vouchers table
            // and has been removed from the current application schema.
        ];

        if (interface_exists(AffiliateReferenceReader::class) && app()->bound(AffiliateReferenceReader::class)
            && interface_exists(ProgramReferenceReader::class) && app()->bound(ProgramReferenceReader::class)) {
            $sections[] = Section::make('Affiliate')
                ->description('Optionally link this voucher to an affiliate for tracking and attribution.')
                ->schema([
                    Grid::make(1)->schema([
                        Select::make('affiliate_id')
                            ->label('Linked Affiliate')
                            ->options(fn (): array => app(AffiliateReferenceReader::class)->options())
                            ->getSearchResultsUsing(fn (string $search): array => app(AffiliateReferenceReader::class)->options($search))
                            ->getOptionLabelUsing(fn ($value): ?string => app(AffiliateReferenceReader::class)->label((string) $value))
                            ->searchable()
                            ->placeholder('Not linked to any affiliate')
                            ->helperText('Used for affiliate conversion tracking when this voucher is redeemed.'),
                    ]),
                ])
                ->collapsible();

            $sections[] = Section::make('Affiliate Commission Override')
                ->description('Override the affiliate\'s default commission rate for this voucher. Per-voucher values take highest priority, then program rules, then the affiliate\'s default.')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            Select::make('affiliate_commission_type')
                                ->label('Commission Type')
                                ->options([
                                    'percentage' => 'Percentage',
                                    'fixed' => 'Fixed Amount',
                                ])
                                ->placeholder('Use default')
                                ->live()
                                ->helperText('Percentage or fixed amount override for the affiliate commission.'),

                            TextInput::make('affiliate_commission_value')
                                ->label('Commission Value')
                                ->numeric()
                                ->minValue(0)
                                ->helperText(
                                    fn (Get $get): string => $get('affiliate_commission_type') === 'percentage'
                                    ? 'Enter as percentage (e.g., 15 for 15%)'
                                    : 'Enter as amount (e.g., 50.00 for RM50)'
                                )
                                ->visible(fn (Get $get): bool => $get('affiliate_commission_type') !== null)
                                ->suffix(fn (Get $get): string => $get('affiliate_commission_type') === 'percentage' ? '%' : '')
                                ->live()
                                ->formatStateUsing(
                                    fn (?int $state, Get $get): ?string => $state !== null
                                    ? $get('affiliate_commission_type') === 'percentage'
                                        ? MoneyHelper::basisPointsToDisplay($state)
                                        : MoneyHelper::centsToDisplay($state)
                                    : null
                                )
                                ->dehydrateStateUsing(
                                    fn (?string $state, Get $get): ?int => $state !== null && $state !== ''
                                    ? $get('affiliate_commission_type') === 'percentage'
                                        ? MoneyHelper::displayToBasisPoints($state)
                                        : MoneyHelper::displayToCents($state)
                                    : null
                                ),

                            Select::make('affiliate_program_id')
                                ->label('Commission Program')
                                ->options(fn (): array => app(ProgramReferenceReader::class)->options())
                                ->getSearchResultsUsing(fn (string $search): array => app(ProgramReferenceReader::class)->options($search))
                                ->getOptionLabelUsing(fn ($value): ?string => app(ProgramReferenceReader::class)->label((string) $value))
                                ->searchable()
                                ->placeholder('No program (use affiliate default)')
                                ->helperText('Applies program commission rules when no per-voucher override is set.'),
                        ]),
                ])
                ->collapsible()
                ->collapsed();

            $sections[] = Section::make('Affiliate Upline Levels')
                ->description('Override upline commission splits for this voucher. When empty, uses the global multi-level settings.')
                ->schema([
                    Repeater::make('affiliate_upline_levels')
                        ->label('Upline Levels')
                        ->schema([
                            TextInput::make('level')
                                ->label('Level')
                                ->numeric()
                                ->required()
                                ->minValue(1)
                                ->maxValue(50)
                                ->helperText('Upline depth (1 = direct parent)'),

                            Select::make('type')
                                ->label('Type')
                                ->options([
                                    'percentage' => 'Percentage of commission',
                                    'fixed' => 'Fixed amount',
                                ])
                                ->default('percentage')
                                ->required()
                                ->live(),

                            TextInput::make('value')
                                ->label('Value')
                                ->numeric()
                                ->required()
                                ->minValue(0)
                                ->step(fn (Get $get): string => $get('type') === 'fixed' ? '0.01' : '0.1')
                                ->formatStateUsing(function ($state, Get $get): mixed {
                                    if ($state === null) {
                                        return null;
                                    }

                                    if ($get('type') === 'fixed') {
                                        return MoneyHelper::centsToDisplay((int) $state);
                                    }

                                    return $state;
                                })
                                ->dehydrateStateUsing(
                                    static fn ($state, Get $get): mixed => self::normalizeUplineValue($state, $get('type'))
                                )
                                ->helperText(fn (Get $get): string => $get('type') === 'fixed'
                                    ? 'Amount in dollars (e.g., 50.00 for $50)'
                                    : 'Percentage of commission (e.g., 5 = 5%)'),
                        ])
                        ->columns(3)
                        ->addActionLabel('Add Upline Level')
                        ->defaultItems(0)
                        ->collapsible(),
                ])
                ->collapsible()
                ->collapsed();
        }

        if ($ownerRegistry->hasDefinitions() && OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            $sections[] = Section::make('Ownership')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            Select::make('owner_type')
                                ->label('Owner Type')
                                ->options($ownerRegistry->options())
                                ->placeholder('Global voucher (no owner)')
                                ->live()
                                ->helperText('Determines which vendor or store can manage this voucher')
                                // Always save as morph map alias
                                ->dehydrateStateUsing(
                                    static function (?string $state) use ($ownerRegistry): ?string {
                                        if ($state === null) {
                                            return null;
                                        }

                                        if (! is_a($state, Model::class, true) || $ownerRegistry->definitionFor($state) === null) {
                                            throw new InvalidArgumentException('Invalid voucher owner type.');
                                        }

                                        return (string) Relation::getMorphAlias($state);
                                    }
                                )
                                // Always load as full class name from morph map alias
                                ->afterStateHydrated(static function (?string $state, Set $set): void {
                                    if ($state !== null) {
                                        $set('owner_type', Relation::getMorphedModel($state));
                                    }
                                }),

                            Select::make('owner_id')
                                ->label('Owner')
                                ->searchable()
                                ->placeholder('Select owner')
                                ->getSearchResultsUsing(static function (Get $get, ?string $search) use ($ownerRegistry): array {
                                    $ownerType = $get('owner_type');

                                    if (! is_string($ownerType) || ! is_a($ownerType, Model::class, true)) {
                                        return [];
                                    }

                                    return $ownerRegistry->search($ownerType, $search);
                                })
                                ->getOptionLabelUsing(static function (Get $get, $value) use ($ownerRegistry): ?string {
                                    $ownerType = $get('owner_type');

                                    if (! is_string($ownerType) || ! is_a($ownerType, Model::class, true) || $value === null) {
                                        return null;
                                    }

                                    return $ownerRegistry->resolveLabelForKey($ownerType, $value);
                                })
                                ->hidden(fn (Get $get): bool => ! is_string($get('owner_type')))
                                ->dehydrated(fn (Get $get): bool => is_string($get('owner_type')))
                                ->helperText('Optional owner assignment when ownership is enabled'),
                        ]),
                ])
                ->collapsible();
        }

        $sections[] = Section::make('Metadata')
            ->schema([
                KeyValue::make('metadata')
                    ->label('Metadata')
                    ->helperText('Attach arbitrary key-value pairs. The target_definition column is managed automatically.')
                    ->keyLabel('Key')
                    ->valueLabel('Value'),
            ])
            ->collapsed();

        return $schema->schema($sections);
    }
}
