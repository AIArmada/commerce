<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Resources\MerchantStatementResource\Tables;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class MerchantStatementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('statement_number')
                    ->label('Statement')
                    ->searchable()
                    ->copyable()
                    ->sortable(),

                TextColumn::make('site.name')
                    ->label('Site')
                    ->sortable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (SettlementStatus | string $state): string => $state instanceof SettlementStatus ? $state->color() : (SettlementStatus::tryFrom((string) $state)?->color() ?? 'gray')),

                TextColumn::make('currency')
                    ->badge(),

                TextColumn::make('leg_count')
                    ->label('Legs')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('commission_minor'), (string) $record->getAttribute('currency')))
                    ->sortable(),

                TextColumn::make('fee_minor')
                    ->label('Fee')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('fee_minor'), (string) $record->getAttribute('currency')))
                    ->toggleable(),

                TextColumn::make('payout_minor')
                    ->label('Payout')
                    ->formatStateUsing(fn (Model $record): string => MoneyFormatter::formatMinor((int) $record->getAttribute('payout_minor'), (string) $record->getAttribute('currency')))
                    ->badge()
                    ->color('success')
                    ->sortable(),

                TextColumn::make('period_start')
                    ->label('Period start')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('period_end')
                    ->label('Period end')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('issued_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('due_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(self::statusOptions()),
            ])
            ->actions([
                Actions\ViewAction::make(),
                Actions\Action::make('issue')
                    ->label('Issue')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === SettlementStatus::Draft)
                    ->action(function (Model $record): void {
                        app(LedgerApi::class)->issueMerchantStatement((string) $record->getKey());

                        Notification::make()
                            ->title('Statement issued')
                            ->success()
                            ->send();
                    }),
                Actions\Action::make('mark_paid')
                    ->label('Mark Paid')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [SettlementStatus::Draft, SettlementStatus::Issued], true))
                    ->form([
                        TextInput::make('payment_reference')
                            ->label('Payment reference')
                            ->maxLength(255)
                            ->nullable(),
                    ])
                    ->action(function (Model $record, array $data): void {
                        $reference = is_string($data['payment_reference'] ?? null) && $data['payment_reference'] !== ''
                            ? $data['payment_reference']
                            : null;

                        app(LedgerApi::class)->markMerchantStatementPaid((string) $record->getKey(), $reference);

                        Notification::make()
                            ->title('Statement marked paid')
                            ->success()
                            ->send();
                    }),
                Actions\Action::make('void')
                    ->label('Void')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [SettlementStatus::Draft, SettlementStatus::Issued], true))
                    ->action(function (Model $record): void {
                        app(LedgerApi::class)->voidMerchantStatement((string) $record->getKey());

                        Notification::make()
                            ->title('Statement voided')
                            ->warning()
                            ->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        $options = [];

        foreach (SettlementStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }
}
