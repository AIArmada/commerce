<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers;

use AIArmada\AffiliateNetwork\Contracts\CreatorPaymentVerifier;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AuthorizeMerchantLedgerAccess;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\LockMaturedLegs;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordCreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Read-only money legs with reversal and adjustment.
 *
 * Legs are posted by conversion flows, so operators cannot create or
 * edit them here — but they can reverse a posted leg (refund,
 * chargeback) with a reason, or adjust a pending/posted leg's revenue.
 */
final class LegsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'legs';

    public function form(Schema $schema): Schema
    {
        return $schema->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('external_reference')
            ->columns([
                TextColumn::make('affiliate_id')
                    ->label('Affiliate ID')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),

                TextColumn::make('external_reference')
                    ->label('Reference')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('event_type')
                    ->label('Event')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('managed_program_id')
                    ->label('Canonical program')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('local_order_id')
                    ->label('Native order')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('metadata.attribution_winner')
                    ->label('Attribution winner')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('coupon_code')
                    ->label('Coupon')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('sub_id')
                    ->label('Sub ID')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('revenue_minor')
                    ->label('Revenue')
                    ->formatStateUsing(fn (NetworkConversionLeg $record): string => MoneyFormatter::formatMinor($record->revenue_minor, $record->revenue_currency ?? $record->commission_currency))
                    ->sortable(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (NetworkConversionLeg $record): string => MoneyFormatter::formatMinor($record->commission_minor, $record->commission_currency))
                    ->badge()
                    ->color('success')
                    ->sortable(),

                TextColumn::make('fee_minor')
                    ->label('Fee')
                    ->formatStateUsing(fn (NetworkConversionLeg $record): string => MoneyFormatter::formatMinor($record->fee_minor, $record->commission_currency))
                    ->toggleable()
                    ->sortable(),

                TextColumn::make('payout_minor')
                    ->label('Creator obligation')
                    ->formatStateUsing(fn (NetworkConversionLeg $record): string => MoneyFormatter::formatMinor($record->payout_minor, $record->commission_currency))
                    ->badge()
                    ->color('info')
                    ->sortable(),

                TextColumn::make('payout_operator')
                    ->label('Payout operator')
                    ->formatStateUsing(fn (PayoutOperator $state): string => $state->value)
                    ->badge()
                    ->toggleable(),

                TextColumn::make('participation_grant_id')
                    ->label('Participation grant')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('participation_accepted_at')
                    ->label('Accepted at')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('fulfilled_at')
                    ->label('Ledger handoff')
                    ->dateTime()
                    ->placeholder('Not handed off')
                    ->toggleable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (LegStatus | string $state): string => $state instanceof LegStatus ? $state->color() : (LegStatus::tryFrom((string) $state)?->color() ?? 'gray'))
                    ->formatStateUsing(fn (LegStatus | string $state): string => $state instanceof LegStatus ? $state->label() : (LegStatus::tryFrom((string) $state)?->label() ?? (string) $state))
                    ->sortable(),

                TextColumn::make('locks_at')
                    ->label('Locks at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('occurred_at')
                    ->label('Occurred')
                    ->dateTime()
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('lock_matured')
                    ->label('Lock matured')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->icon('heroicon-o-lock-closed')
                    ->color('info')
                    ->requiresConfirmation()
                    ->action(function (): void {
                        app(LockMaturedLegs::class)->forMerchantOffer((string) $this->getOwnerRecord()->getKey());
                    }),
            ])
            ->actions([
                Action::make('record_creator_payment')
                    ->label('Record verified creator payment')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (NetworkConversionLeg $record): bool => $record->status === LegStatus::Posted && $record->parent_leg_id === null && $record->payout_operator === PayoutOperator::HostManual && app()->bound(CreatorPaymentVerifier::class))
                    ->form([
                        TextInput::make('reference')
                            ->label('Independent payment reference')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(function (NetworkConversionLeg $record, array $data): void {
                        try {
                            app(AuthorizeMerchantLedgerAccess::class)->leg($record);
                            app(RecordCreatorPayment::class)->execute($record->id, (string) $data['reference']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reference' => $exception->getMessage()]);
                        }
                    }),

                Action::make('reverse')
                    ->label('Reverse')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->color('danger')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (NetworkConversionLeg $record): bool => $record->status === LegStatus::Posted && $record->parent_leg_id === null)
                    ->form([
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120)
                            ->placeholder('refund, chargeback, clawback…'),
                    ])
                    ->action(function (NetworkConversionLeg $record, array $data): void {
                        try {
                            $authorizedSiteId = app(AuthorizeMerchantLedgerAccess::class)->leg($record);
                            $correction = $record->managed_program_id !== null && $record->source_event_key !== null
                                ? app(ProgramAttributionAuthority::class)->verifyManagedCorrection($record->site_id ?? throw new InvalidArgumentException('Missing merchant site.'), $record->external_reference, $record->event_type, 'void', 'reverse')
                                : null;
                            app(ReverseConversionLeg::class)->execute((string) $record->getKey(), (string) $data['reason'], $correction, authorizedSiteId: $authorizedSiteId);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }
                    }),

                Action::make('adjust')
                    ->label('Adjust')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->color('warning')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->visible(fn (NetworkConversionLeg $record): bool => in_array($record->status, [LegStatus::Pending, LegStatus::Posted], true) && $record->parent_leg_id === null)
                    ->form([
                        TextInput::make('adjustment_reference')
                            ->label('Adjustment reference')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('delta_revenue_minor')
                            ->label('Revenue delta (minor)')
                            ->rule('integer')
                            ->required(),
                        TextInput::make('new_commission_minor')
                            ->label('New external commission total (minor)')
                            ->rule('integer')
                            ->minValue(0)
                            ->visible(fn (NetworkConversionLeg $record): bool => $record->managed_program_id === null)
                            ->required(fn (NetworkConversionLeg $record): bool => $record->managed_program_id === null),
                        TextInput::make('commission_evidence_reference')
                            ->label('Merchant commission evidence reference')
                            ->maxLength(120)
                            ->visible(fn (NetworkConversionLeg $record): bool => $record->managed_program_id === null)
                            ->required(fn (NetworkConversionLeg $record): bool => $record->managed_program_id === null),
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120),
                    ])
                    ->action(function (NetworkConversionLeg $record, array $data): void {
                        try {
                            $authorizedSiteId = app(AuthorizeMerchantLedgerAccess::class)->leg($record);
                            $correction = $record->managed_program_id !== null && $record->source_event_key !== null
                                ? app(ProgramAttributionAuthority::class)->verifyManagedCorrection($record->site_id ?? throw new InvalidArgumentException('Missing merchant site.'), $record->external_reference, $record->event_type, (string) $data['adjustment_reference'], 'adjust')
                                : null;
                            app(AdjustConversionLeg::class)->execute(
                                (string) $record->getKey(),
                                (string) $data['adjustment_reference'],
                                (int) $data['delta_revenue_minor'],
                                (string) $data['reason'],
                                newCommissionMinor: isset($data['new_commission_minor']) ? (int) $data['new_commission_minor'] : null,
                                commissionEvidenceReference: $data['commission_evidence_reference'] ?? null,
                                sourceCorrection: $correction,
                                authorizedSiteId: $authorizedSiteId,
                            );
                        } catch (CapExceededException | InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['delta_revenue_minor' => $exception->getMessage()]);
                        }
                    }),
            ])
            ->bulkActions([]);
    }
}
