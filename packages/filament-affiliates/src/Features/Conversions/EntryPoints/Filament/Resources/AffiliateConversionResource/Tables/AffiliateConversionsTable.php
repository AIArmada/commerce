<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;
use AIArmada\FilamentAffiliates\Support\AffiliateGate;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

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
                    ->formatStateUsing(fn (AffiliateConversion $record): string => MoneyFormatter::formatMinor($record->commission_minor, $record->commission_currency))
                    ->badge()
                    ->color(fn (AffiliateConversion $record): string => $record->commission_minor < 0 ? 'danger' : 'success')
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (ConversionStatus | string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (ConversionStatus | string $state): string => self::statusLabel($state))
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
                    ->options(ConversionStatus::options()),
            ])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (AffiliateConversion $record): string => AffiliateConversionResource::getUrl('view', ['record' => $record])),
                Action::make('cart')
                    ->label('Cart')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->visible(fn () => app(CartBridge::class)->isAvailable())
                    ->url(fn (AffiliateConversion $record): ?string => app(CartBridge::class)->resolveUrl(
                        $record->subject_key,
                        $record->subject_instance
                    ))
                    ->openUrlInNewTab(),
                Action::make('voucher')
                    ->label('Voucher')
                    ->icon(Heroicon::OutlinedTicket)
                    ->visible(fn (AffiliateConversion $record): bool => $record->voucher_code !== null && app(VoucherBridge::class)->isAvailable())
                    ->url(fn (AffiliateConversion $record): ?string => app(VoucherBridge::class)->resolveUrl($record->voucher_code))
                    ->openUrlInNewTab(),
                Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->icon(Heroicon::OutlinedCheck)
                    ->authorize(fn (?AffiliateConversion $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliateConversion::class, $record))
                    ->visible(fn (AffiliateConversion $record): bool => $record->conversion_type !== 'adjustment' && $record->status->canTransitionTo(ApprovedConversion::class))
                    ->requiresConfirmation()
                    ->action(fn (AffiliateConversion $record): bool => self::updateStatus($record, ApprovedConversion::class)),
                Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->icon(Heroicon::OutlinedXMark)
                    ->authorize(fn (?AffiliateConversion $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliateConversion::class, $record))
                    ->visible(fn (AffiliateConversion $record): bool => $record->conversion_type !== 'adjustment' && $record->status->canTransitionTo(RejectedConversion::class))
                    ->requiresConfirmation()
                    ->action(fn (AffiliateConversion $record): bool => self::updateStatus($record, RejectedConversion::class)),
                Action::make('mark_paid')
                    ->label('Mark Paid')
                    ->color('primary')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->authorize(fn (?AffiliateConversion $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliateConversion::class, $record))
                    ->visible(fn (AffiliateConversion $record): bool => $record->conversion_type !== 'adjustment' && $record->status->canTransitionTo(PaidConversion::class))
                    ->requiresConfirmation()
                    ->action(fn (AffiliateConversion $record): bool => self::updateStatus($record, PaidConversion::class)),
                Action::make('reverse')
                    ->label('Reverse')
                    ->color('danger')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->authorize(fn (?AffiliateConversion $record = null): bool => AffiliateGate::recordOrPermission('update', AffiliateConversion::class, $record))
                    ->visible(fn (AffiliateConversion $record): bool => $record->conversion_type !== 'adjustment' && $record->status->canTransitionTo(ReversedConversion::class))
                    ->form([
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120)
                            ->placeholder('refund, chargeback, clawback…'),
                    ])
                    ->action(function (AffiliateConversion $record, array $data): void {
                        self::reverse($record, (string) $data['reason']);
                    }),
            ])
            ->bulkActions([]);
    }

    public static function statusColor(ConversionStatus | string $state): string
    {
        return ConversionStatus::fromString($state)->color();
    }

    public static function statusLabel(ConversionStatus | string $state): string
    {
        return ConversionStatus::fromString($state)->label();
    }

    public static function reverse(AffiliateConversion $record, string $reason): void
    {
        Gate::authorize('update', $record);

        app(ConversionAdministration::class)->reverse((string) $record->getKey(), $reason);
    }

    public static function updateStatus(AffiliateConversion $record, ConversionStatus | string $status): bool
    {
        Gate::authorize('update', $record);

        return app(ConversionAdministration::class)->transition(
            (string) $record->getKey(),
            ConversionStatus::normalize($status),
        );
    }
}
