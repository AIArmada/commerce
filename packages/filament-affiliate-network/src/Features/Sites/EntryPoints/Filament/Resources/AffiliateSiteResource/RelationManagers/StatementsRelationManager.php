<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\RelationManagers;

use AIArmada\AffiliateNetwork\Contracts\MerchantCreditAuthorization;
use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AllocateMerchantCredit;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\Api\StatementLinks;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class StatementsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'statements';

    public function form(Schema $schema): Schema
    {
        return $schema->schema([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withoutGlobalScope(OwnerScope::class))
            ->recordTitleAttribute('statement_number')
            ->columns([
                TextColumn::make('statement_number')
                    ->label('Statement')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('period_start')
                    ->label('Period start')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('period_end')
                    ->label('Period end')
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('leg_count')
                    ->label('Legs')
                    ->numeric(),

                TextColumn::make('commission_minor')
                    ->label('Commission')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->commission_minor, $record->currency)),

                TextColumn::make('fee_minor')
                    ->label('Fee')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->fee_minor, $record->currency))
                    ->toggleable(),

                TextColumn::make('received_minor')
                    ->label('Verified receipts')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->received_minor, $record->currency))
                    ->sortable(),

                TextColumn::make('credit_applied_minor')
                    ->label('Applied credits')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->credit_applied_minor, $record->currency))
                    ->sortable(),

                TextColumn::make('credit_allocated_minor')
                    ->label('Allocated credit')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->credit_allocated_minor, $record->currency))
                    ->sortable(),

                TextColumn::make('payout_minor')
                    ->label('Payout')
                    ->formatStateUsing(fn (MerchantStatement $record): string => MoneyFormatter::formatMinor($record->payout_minor, $record->currency))
                    ->badge()
                    ->color('success'),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (SettlementStatus | string $state): string => $state instanceof SettlementStatus ? $state->label() : (SettlementStatus::tryFrom((string) $state)?->label() ?? (string) $state))
                    ->color(fn (SettlementStatus | string $state): string => $state instanceof SettlementStatus ? $state->color() : (SettlementStatus::tryFrom((string) $state)?->color() ?? 'gray')),

                TextColumn::make('due_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->headerActions([])
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->url(fn (MerchantStatement $record): string => app(StatementLinks::class)->view((string) $record->getKey())),

                Action::make('issue')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->label('Issue')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('info')
                    ->requiresConfirmation()
                    ->visible(fn (MerchantStatement $record): bool => $record->status === SettlementStatus::Draft)
                    ->action(function (MerchantStatement $record): void {
                        app(IssueMerchantStatement::class)->execute((string) $record->getKey());

                        Notification::make()
                            ->title('Statement issued')
                            ->success()
                            ->send();
                    }),

                Action::make('record_payment')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->label('Record Verified Payment')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (MerchantStatement $record): bool => $record->status === SettlementStatus::Issued && $record->outstandingMinor() > 0 && app()->bound(MerchantPaymentVerifier::class))
                    ->form([
                        TextInput::make('payment_reference')
                            ->label('Payment reference')
                            ->maxLength(255)
                            ->required(),
                    ])
                    ->action(function (MerchantStatement $record, array $data): void {
                        $reference = is_string($data['payment_reference'] ?? null) && $data['payment_reference'] !== ''
                            ? $data['payment_reference']
                            : '';

                        $result = app(RecordMerchantPayment::class)->execute((string) $record->getKey(), $reference);

                        Notification::make()
                            ->title(in_array($result->status, [SettlementStatus::Paid, SettlementStatus::CreditSettled], true) ? 'Merchant statement settled' : 'Partial merchant payment verified')
                            ->success()
                            ->send();
                    }),

                Action::make('allocate_credit')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->label('Allocate authorized credit')
                    ->icon('heroicon-o-document-minus')
                    ->visible(fn (MerchantStatement $record): bool => $record->status === SettlementStatus::Issued && $record->outstandingMinor() > 0 && app()->bound(MerchantCreditAuthorization::class))
                    ->form([
                        TextInput::make('credit_statement_id')->label('Credit statement ID')->required(),
                        TextInput::make('amount_minor')->label('Amount (minor units)')->integer()->minValue(1)->required(),
                        TextInput::make('reference')->label('Authorization reference')->maxLength(255)->required(),
                    ])
                    ->action(function (MerchantStatement $record, array $data): void {
                        $result = app(AllocateMerchantCredit::class)->execute(
                            (string) $data['credit_statement_id'],
                            $record->id,
                            (int) $data['amount_minor'],
                            (string) $data['reference'],
                        );

                        Notification::make()
                            ->title($result->status === SettlementStatus::CreditSettled ? 'Merchant receivable settled by credit' : 'Merchant credit allocated')
                            ->success()
                            ->send();
                    }),
                Action::make('void')
                    ->authorize(fn (): bool => NetworkAdminAccess::allows())
                    ->label('Void')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (MerchantStatement $record): bool => in_array($record->status, [SettlementStatus::Draft, SettlementStatus::Issued], true) && $record->received_minor === 0 && $record->credit_applied_minor === 0 && $record->credit_allocated_minor === 0)
                    ->action(function (MerchantStatement $record): void {
                        app(VoidMerchantStatement::class)->execute((string) $record->getKey());

                        Notification::make()
                            ->title('Statement voided')
                            ->warning()
                            ->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }
}
