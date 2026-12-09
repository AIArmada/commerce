<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\Schemas;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\FilamentAffiliates\Features\Programs\Api\ProgramAdminLinks;
use AIArmada\FilamentVouchers\Support\ConditionTargetDisplay;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Wallet\Api\WalletStatistics;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class VoucherInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $components = [
            Section::make('Voucher Overview')
                ->schema([
                    Grid::make(2)
                        ->schema([
                            TextEntry::make('code')
                                ->label('Code')
                                ->copyable()
                                ->badge(),

                            TextEntry::make('name')
                                ->label('Name'),
                        ]),

                    Grid::make(3)
                        ->schema([
                            TextEntry::make('type')
                                ->label('Type')
                                ->formatStateUsing(static fn (VoucherType | string $state): string => $state instanceof VoucherType ? $state->label() : VoucherType::from($state)->label())
                                ->badge(),

                            TextEntry::make('value_label')
                                ->label('Value'),

                            TextEntry::make('effective_status')
                                ->label('Status')
                                ->formatStateUsing(static fn (mixed $state): string => app(LifecycleApi::class)->voucherStatusLabel(is_string($state) ? $state : (string) $state))
                                ->badge(),
                        ]),

                    Grid::make(3)
                        ->schema([
                            TextEntry::make('starts_at')
                                ->label('Starts')
                                ->dateTime(),

                            TextEntry::make('expires_at')
                                ->label('Expires')
                                ->dateTime(),

                            TextEntry::make('owner_display_name')
                                ->label('Owner')
                                ->default('Global'),
                        ]),
                ]),

            Section::make('Condition Target')
                ->schema([
                    Grid::make(4)
                        ->schema([
                            TextEntry::make('condition_target_preset')
                                ->label('Preset')
                                ->state(static function ($record): string {
                                    $metadata = is_array($record->metadata ?? null) ? $record->metadata : [];

                                    return ConditionTargetDisplay::presetLabel(
                                        $record->target_definition
                                            ?? ($metadata['target_definition'] ?? null)
                                    );
                                })
                                ->badge(),

                            TextEntry::make('condition_target_scope')
                                ->label('Scope')
                                ->state(static function ($record): string {
                                    $metadata = is_array($record->metadata ?? null) ? $record->metadata : [];
                                    $scope = data_get($record, 'target_definition.scope')
                                        ?? data_get($metadata, 'target_definition.scope')
                                        ?? 'cart';

                                    return mb_strtoupper((string) $scope);
                                })
                                ->badge(),

                            TextEntry::make('condition_target_phase')
                                ->label('Phase')
                                ->state(static function ($record): string {
                                    $metadata = is_array($record->metadata ?? null) ? $record->metadata : [];
                                    $phase = data_get($record, 'target_definition.phase')
                                        ?? data_get($metadata, 'target_definition.phase')
                                        ?? 'cart_subtotal';

                                    return str_replace('_', ' ', (string) $phase);
                                })
                                ->badge(),

                            TextEntry::make('condition_target_application')
                                ->label('Application')
                                ->state(static function ($record): string {
                                    $metadata = is_array($record->metadata ?? null) ? $record->metadata : [];
                                    $application = data_get($record, 'target_definition.application')
                                        ?? data_get($metadata, 'target_definition.application')
                                        ?? 'aggregate';

                                    return str_replace('_', ' ', (string) $application);
                                })
                                ->badge(),

                            TextEntry::make('condition_target_dsl_display')
                                ->label('Target DSL')
                                ->state(static function ($record): string {
                                    $metadata = is_array($record->metadata ?? null) ? $record->metadata : [];

                                    return ConditionTargetDisplay::dsl(
                                        $record->target_definition
                                            ?? ($metadata['target_definition'] ?? null)
                                    );
                                })
                                ->copyable()
                                ->formatStateUsing(static fn (string $state): string => $state)
                                ->columnSpanFull(),
                        ]),
                ])
                ->collapsible(),

            Section::make('Promotion Source')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('promotion_source_name')
                                ->label('Promotion'),

                            TextEntry::make('promotion_source_code')
                                ->label('Promotion Code')
                                ->badge()
                                ->placeholder('—'),

                            TextEntry::make('promotion_source_id')
                                ->label('Promotion ID')
                                ->copyable(),
                        ]),
                ])
                ->visible(static function ($record = null): bool {
                    if ($record === null) {
                        return true;
                    }

                    return $record->promotion_source_label !== null || $record->promotion_source_id !== null;
                }),
        ];

        if (interface_exists(ProgramReferenceReader::class) && app()->bound(ProgramReferenceReader::class)) {
            $components[] = Section::make('Affiliate Commission')
                ->schema([
                    Grid::make(3)
                        ->schema([
                            TextEntry::make('affiliate_commission_type')
                                ->label('Commission Type')
                                ->state(
                                    static fn ($record): string => $record->getAttribute('affiliate_commission_type') instanceof CommissionType
                                        ? $record->getAttribute('affiliate_commission_type')->label()
                                        : 'Default (from affiliate/program)'
                                )
                                ->badge()
                                ->color(fn ($record): string => $record->getAttribute('affiliate_commission_type') instanceof CommissionType ? 'warning' : 'gray')
                                ->placeholder('Default'),

                            TextEntry::make('affiliate_commission_value')
                                ->label('Commission Value')
                                ->state(
                                    static fn ($record): string => $record->getAttribute('affiliate_commission_value') !== null
                                        ? (
                                            $record->getAttribute('affiliate_commission_type') === CommissionType::Percentage
                                                ? MoneyHelper::formatPercentage((int) $record->getAttribute('affiliate_commission_value'))
                                                : MoneyHelper::formatMoney((int) $record->getAttribute('affiliate_commission_value'), (string) $record->getAttribute('currency'))
                                        )
                                        : '—'
                                )
                                ->placeholder('—'),

                            TextEntry::make('affiliate_program_name')
                                ->label('Commission Program')
                                ->state(static fn (Model $record): ?string => $record->getAttribute('affiliate_program_id') === null
                                    ? null
                                    : app(ProgramReferenceReader::class)->label((string) $record->getAttribute('affiliate_program_id')))
                                ->url(static function (Model $record): ?string {
                                    if ($record->getAttribute('affiliate_program_id') === null
                                        || ! app(ProgramReferenceReader::class)->exists((string) $record->getAttribute('affiliate_program_id'))
                                        || ! interface_exists(ProgramAdminLinks::class)
                                        || ! app()->bound(ProgramAdminLinks::class)) {
                                        return null;
                                    }

                                    return app(ProgramAdminLinks::class)->view((string) $record->getAttribute('affiliate_program_id'));
                                })
                                ->placeholder('No program'),
                        ]),

                    TextEntry::make('affiliate_upline_levels')
                        ->label('Upline Levels')
                        ->state(
                            static fn ($record): string => is_array($record->affiliate_upline_levels)
                                ? collect($record->affiliate_upline_levels)
                                    ->map(static fn (array $level): string => self::formatUplineLevel($level, $record->currency ?? 'MYR'))
                                    ->implode(', ')
                                : 'Global config'
                        )
                        ->placeholder('Global config'),
                ])
                ->collapsible();
        }

        $components[] = Section::make('Usage Metrics')
            ->schema([
                Grid::make(4)
                    ->schema([
                        TextEntry::make('applied_count')
                            ->label('Applied')
                            ->badge()
                            ->tooltip('Number of times this voucher has been applied to carts'),

                        TextEntry::make('usages_count')
                            ->label('Redeemed')
                            ->state(static fn ($record): int => app(LifecycleApi::class)->usageCount((string) $record->getKey()))
                            ->badge(),

                        TextEntry::make('remaining_uses')
                            ->label('Remaining')
                            ->state(static fn ($record): string => Str::of((string) ($record->getAttribute('remaining_uses') ?? '∞'))->toString())
                            ->badge(),

                        TextEntry::make('usageProgress')
                            ->label('Usage %')
                            ->state(static fn ($record): string => $record->usageProgress === null ? '—' : number_format($record->usageProgress, 1) . '%')
                            ->badge(),
                    ]),
            ]);

        $components[] = Section::make('Wallet Statistics')
            ->description('Vouchers saved to user wallets for future use')
            ->schema(static function (?Model $record = null): array {
                $counts = $record === null
                    ? ['total' => 0, 'available' => 0, 'claimed' => 0, 'redeemed' => 0]
                    : app(WalletStatistics::class)->forVoucher((string) $record->getKey());

                return [
                    Grid::make(4)
                        ->schema([
                            TextEntry::make('wallet_entries_count')
                                ->label('Total in Wallets')
                                ->state($counts['total'])
                                ->badge()
                                ->color('primary'),

                            TextEntry::make('wallet_available_count')
                                ->label('Available')
                                ->state($counts['available'])
                                ->badge()
                                ->color('success'),

                            TextEntry::make('wallet_claimed_count')
                                ->label('Claimed')
                                ->state($counts['claimed'])
                                ->badge()
                                ->color('warning'),

                            TextEntry::make('wallet_redeemed_count')
                                ->label('Redeemed')
                                ->state($counts['redeemed'])
                                ->badge()
                                ->color('danger'),
                        ]),
                ];
            });

        $components[] = Section::make('Description')
            ->schema([
                TextEntry::make('description')
                    ->label('Description')
                    ->markdown()
                    ->default('-'),
            ]);

        return $schema->components($components);
    }

    /**
     * @param  array{level?: int, type?: string, value?: int}  $level
     */
    private static function formatUplineLevel(array $level, string $currency = 'MYR'): string
    {
        $label = 'Level ' . ($level['level'] ?? '?') . ': ';

        $type = $level['type'] ?? null;

        if ($type === 'fixed') {
            return $label . MoneyHelper::formatMoney((int) ($level['value'] ?? 0), $currency);
        }

        if ($type === 'percentage') {
            return $label . ($level['value'] ?? 0) . '% of commission';
        }

        return $label . '—';
    }
}
