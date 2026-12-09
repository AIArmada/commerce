<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardPayoutResource\Tables;

use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RewardPayoutsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('requested_at', 'desc')
            ->columns([
                TextColumn::make('first_reference')->label('Reference')->searchable(),
                TextColumn::make('recipient_label')
                    ->label('Recipient')
                    ->state(fn (Model $record): string => RewardAdminPresenter::awardRecipientLabel(
                        (string) $record->getAttribute('award_id'),
                        '—',
                    )),
                TextColumn::make('amount_minor')->label('Amount (minor)')->numeric(),
                TextColumn::make('currency')->badge(),
                TextColumn::make('processor')->badge(),
                TextColumn::make('destination')
                    ->label('Destination')
                    ->state(static function (Model $record): string {
                        $snapshot = $record->getAttribute('payee_snapshot');
                        $snapshot = is_array($snapshot) ? $snapshot : [];

                        return (string) ($snapshot['account_ref'] ?? $snapshot['account_display'] ?? '—');
                    }),
                TextColumn::make('status')->badge(),
                TextColumn::make('requested_at')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'requested' => 'Requested',
                    'approved' => 'Approved',
                    'submitting' => 'Submitting',
                    'submitted' => 'Submitted',
                    'confirming' => 'Confirming',
                    'confirmed' => 'Confirmed',
                    'cancelling' => 'Cancelling',
                    'cancel_confirmed' => 'Cancel confirmed',
                    'reconciling' => 'Reconciling',
                    'failed' => 'Failed',
                    'unknown' => 'Unknown',
                    'cancelled' => 'Cancelled',
                ]),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Independently approve payout')
                    ->modalDescription('The approver must differ from the recipient and the requester.')
                    ->schema([Textarea::make('reason')->label('Approval reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardPayoutRequestStatus::Requested)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canOperatePayout($record, 'approve'), 403);

                        try {
                            app(RewardFinanceAdminApi::class)->approvePayout((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Payout approved')->success()->send();
                    }),
                Action::make('submit')
                    ->label('Submit')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Submit through the payout rail')
                    ->modalDescription('Posts the fixed-amount backing and drives the configured processor. Provider calls run outside transactions via the durable operation.')
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [RewardPayoutRequestStatus::Approved, RewardPayoutRequestStatus::Unknown], true))
                    ->action(function (Model $record): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canOperatePayout($record, 'submit'), 403);

                        try {
                            app(RewardFinanceAdminApi::class)->submitPayout((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()->title('Submission refused')->body($exception->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Payout submitted')->success()->send();
                    }),
                Action::make('confirm')
                    ->label('Confirm bank transfer')
                    ->icon(Heroicon::OutlinedBuildingLibrary)
                    ->color('success')
                    ->modalHeading('Independently confirm the bank transfer')
                    ->modalDescription('Manual confirmation with bank evidence. The confirmer must differ from the recipient and the requester.')
                    ->schema([TextInput::make('bank_reference')->label('Bank reference')->required()->maxLength(191)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardPayoutRequestStatus::Submitted)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canOperatePayout($record, 'confirm'), 403);

                        try {
                            app(RewardFinanceAdminApi::class)->confirmPayout((string) $record->getKey(), ['bank_reference' => (string) $data['bank_reference']], 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['bank_reference' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Payout confirmed')->success()->send();
                    }),
                Action::make('reconcile')
                    ->label('Reconcile')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Reconcile payout')
                    ->modalDescription('Re-queries the provider under a durable settle claim. Late completion is accepted; confirmed failure releases the reservation; a stuck send is demoted only after its operation lease expires.')
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [
                        RewardPayoutRequestStatus::Unknown,
                        RewardPayoutRequestStatus::Submitted,
                        RewardPayoutRequestStatus::Submitting,
                        RewardPayoutRequestStatus::Confirming,
                        RewardPayoutRequestStatus::Reconciling,
                    ], true))
                    ->action(function (Model $record): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canOperatePayout($record, 'reconcile'), 403);

                        try {
                            app(RewardFinanceAdminApi::class)->reconcilePayout((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()->title('Reconciliation refused')->body($exception->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Payout reconciled')->success()->send();
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel payout')
                    ->modalDescription('Provider-backed payouts persist a durable cancellation claim before the provider is asked. An unconfirmed cancel keeps the reservation and restores the prior state — reconcile instead.')
                    ->schema([Textarea::make('reason')->label('Cancellation reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [
                        RewardPayoutRequestStatus::Requested,
                        RewardPayoutRequestStatus::Approved,
                        RewardPayoutRequestStatus::Submitted,
                        RewardPayoutRequestStatus::Unknown,
                        RewardPayoutRequestStatus::Cancelling,
                        RewardPayoutRequestStatus::CancelConfirmed,
                    ], true))
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canOperatePayout($record, 'cancel'), 403);

                        try {
                            app(RewardFinanceAdminApi::class)->cancelPayout((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Payout cancelled')->success()->send();
                    }),
            ]);
    }
}
