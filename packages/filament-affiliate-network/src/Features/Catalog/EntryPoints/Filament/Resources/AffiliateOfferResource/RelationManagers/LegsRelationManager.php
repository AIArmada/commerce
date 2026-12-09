<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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

                TextColumn::make('coupon_code')
                    ->label('Coupon')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('sub_id')
                    ->label('Sub ID')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('revenue_minor')
                    ->label('Revenue')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('revenue_minor'), (string) ($record->getAttribute('revenue_currency') ?? $record->getAttribute('commission_currency'))))
                    ->sortable(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('commission_minor'), (string) $record->getAttribute('commission_currency')))
                    ->badge()
                    ->color('success')
                    ->sortable(),

                TextColumn::make('fee_minor')
                    ->label('Fee')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('fee_minor'), (string) $record->getAttribute('commission_currency')))
                    ->toggleable()
                    ->sortable(),

                TextColumn::make('payout_minor')
                    ->label('Payout')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('payout_minor'), (string) $record->getAttribute('commission_currency')))
                    ->badge()
                    ->color('info')
                    ->sortable(),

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
                        app(LedgerApi::class)->lockMaturedLegs();
                    }),
            ])
            ->actions([
                Action::make('reverse')
                    ->label('Reverse')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->color('danger')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === LegStatus::Posted && $record->getAttribute('parent_leg_id') === null)
                    ->form([
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120)
                            ->placeholder('refund, chargeback, clawback…'),
                    ])
                    ->action(function (Model $record, array $data): void {
                        try {
                            app(LedgerApi::class)->reverseConversionLeg((string) $record->getKey(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }
                    }),

                Action::make('adjust')
                    ->label('Adjust')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->color('warning')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [LegStatus::Pending, LegStatus::Posted], true) && $record->getAttribute('parent_leg_id') === null)
                    ->form([
                        TextInput::make('adjustment_reference')
                            ->label('Adjustment reference')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('delta_revenue_minor')
                            ->label('Revenue delta (minor)')
                            ->rule('integer')
                            ->required(),
                        TextInput::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(120),
                    ])
                    ->action(function (Model $record, array $data): void {
                        try {
                            app(LedgerApi::class)->adjustConversionLeg(
                                (string) $record->getKey(),
                                (string) $data['adjustment_reference'],
                                (int) $data['delta_revenue_minor'],
                                (string) $data['reason'],
                            );
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['delta_revenue_minor' => $exception->getMessage()]);
                        }
                    }),
            ])
            ->bulkActions([]);
    }
}
