<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables;

use AIArmada\Affiliates\Enums\ConversionStatus as ConversionStatusEnum;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Stringable;

final class AffiliateConversionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('affiliate_code')
                    ->label('Affiliate')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('external_reference')
                    ->label('Reference')
                    ->icon(Heroicon::OutlinedReceiptPercent)
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('conversion_type')
                    ->label('Type')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('event_type')
                    ->label('Event')
                    ->toggleable(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('commission_minor'), (string) $record->getAttribute('commission_currency')))
                    ->badge()
                    ->color(fn (Model $record): string => (int) $record->getAttribute('commission_minor') < 0 ? 'danger' : 'success')
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (mixed $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (mixed $state): string => self::statusLabel($state))
                    ->sortable(),

                TextColumn::make('origin')
                    ->label('Origin')
                    ->badge()
                    ->placeholder('—')
                    ->toggleable()
                    ->sortable(),

                TextColumn::make('source_ref')
                    ->label('Source Ref')
                    ->placeholder('—')
                    ->copyable()
                    ->toggleable()
                    ->searchable(),

                TextColumn::make('occurred_at')
                    ->label('Occurred')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(app(ConversionAdministration::class)->conversionStatusOptions()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (Model $record): string => AffiliateConversionResource::getUrl('view', ['record' => $record])),
                Action::make('cart')
                    ->label('Cart')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->visible(fn () => app(CartBridge::class)->isAvailable())
                    ->url(fn (Model $record): ?string => app(CartBridge::class)->resolveUrl(
                        self::nullableString($record->getAttribute('subject_key')),
                        self::nullableString($record->getAttribute('subject_instance'))
                    ))
                    ->openUrlInNewTab(),
                Action::make('voucher')
                    ->label('Voucher')
                    ->icon(Heroicon::OutlinedTicket)
                    ->visible(fn (Model $record): bool => $record->getAttribute('voucher_code') !== null && app(VoucherBridge::class)->isAvailable())
                    ->url(fn (Model $record): ?string => app(VoucherBridge::class)->resolveUrl(self::nullableString($record->getAttribute('voucher_code'))))
                    ->openUrlInNewTab(),
                Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->icon(Heroicon::OutlinedCheck)
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(self::statusString($record->getAttribute('status')), ConversionStatusEnum::Approved->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => self::updateStatus($record, ConversionStatusEnum::Approved->value)),
                Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->icon(Heroicon::OutlinedXMark)
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(self::statusString($record->getAttribute('status')), ConversionStatusEnum::Rejected->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => self::updateStatus($record, ConversionStatusEnum::Rejected->value)),
                Action::make('mark_paid')
                    ->label('Mark Paid')
                    ->color('primary')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(self::statusString($record->getAttribute('status')), ConversionStatusEnum::Paid->value))
                    ->requiresConfirmation()
                    ->action(fn (Model $record): bool => self::updateStatus($record, ConversionStatusEnum::Paid->value)),
                Action::make('reverse')
                    ->label('Reverse')
                    ->color('danger')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->authorize(fn (): bool => FilamentPermission::hasAnyAbility(['affiliate_conversion.update', 'affiliate.approve']))
                    ->visible(fn (Model $record): bool => $record->getAttribute('conversion_type') !== 'adjustment' && app(ConversionAdministration::class)->conversionCanTransitionTo(self::statusString($record->getAttribute('status')), ConversionStatusEnum::Reversed->value))
                    ->form([
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120)
                            ->placeholder('refund, chargeback, clawback…'),
                    ])
                    ->action(function (Model $record, array $data): void {
                        self::reverse($record, (string) $data['reason']);
                    }),
            ])
            ->bulkActions([]);
    }

    public static function statusColor(mixed $state): string
    {
        return app(ConversionAdministration::class)->conversionStatusColor(self::statusString($state));
    }

    public static function statusLabel(mixed $state): string
    {
        return app(ConversionAdministration::class)->conversionStatusLabel(self::statusString($state));
    }

    public static function reverse(Model $record, string $reason): void
    {
        Gate::authorize('update', $record);

        app(ConversionAdministration::class)->reverse((string) $record->getKey(), $reason);
    }

    public static function updateStatus(Model $record, string $status): bool
    {
        Gate::authorize('update', $record);

        return app(ConversionAdministration::class)->transition(
            (string) $record->getKey(),
            app(ConversionAdministration::class)->normalizeConversionStatus($status),
        );
    }

    public static function statusString(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return is_scalar($state) ? (string) $state : ($state instanceof Stringable ? (string) $state : '');
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
