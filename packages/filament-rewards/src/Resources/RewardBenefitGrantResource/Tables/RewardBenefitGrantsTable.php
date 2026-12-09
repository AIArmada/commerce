<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardBenefitGrantResource\Tables;

use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Enums\RewardBenefitGrantStatus;
use AIArmada\Rewards\Features\Benefits\Api\RewardBenefitAdminApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RewardBenefitGrantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('reserved_at', 'desc')
            ->columns([
                TextColumn::make('grant_key')->label('Grant')->searchable(),
                TextColumn::make('item_title')
                    ->label('Benefit')
                    ->state(static function (Model $record): string {
                        $item = $record->getRelationValue('item');

                        return $item instanceof Model
                            ? (string) ($item->getAttribute('title') ?? $record->getAttribute('item_id'))
                            : (string) $record->getAttribute('item_id');
                    }),
                TextColumn::make('recipient_label')
                    ->label('Recipient')
                    ->state(fn (Model $record): string => RewardAdminPresenter::recipientLabelFor($record))
                    ->searchable(query: fn ($query, string $search) => $query->where('recipient_id', $search)),
                TextColumn::make('quantity')->numeric(),
                TextColumn::make('status')->badge(),
                TextColumn::make('fulfillment_adapter')->label('Adapter')->badge(),
                TextColumn::make('external_ref')->label('Ref')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    'reserved' => 'Reserved',
                    'issuing' => 'Issuing',
                    'issued' => 'Issued',
                    'revoking' => 'Revoking',
                    'consumed' => 'Consumed',
                    'cancelled' => 'Cancelled',
                    'revoked' => 'Revoked',
                    'expired' => 'Expired',
                ]),
            ])
            ->recordActions([
                Action::make('fulfill')
                    ->label('Fulfill')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Fulfill grant')
                    ->modalDescription('Captures held points, consumes held stock, and issues once. Manual handoffs need a reference; coupons issue from frozen voucher terms.')
                    ->schema([TextInput::make('handoff_reference')->label('Handoff reference (manual only)')->maxLength(191)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitGrantStatus::Reserved)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('fulfill', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->fulfillGrant((string) $record->getKey(), array_filter(['handoff_reference' => (string) ($data['handoff_reference'] ?? '')]), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['handoff_reference' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Grant fulfilled')->success()->send();
                    }),
                Action::make('consume')
                    ->label('Record use')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('primary')
                    ->modalHeading('Record benefit use')
                    ->modalDescription('Coupons consume only on canonical recipient usage; the usage id auto-resolves when omitted.')
                    ->schema([
                        TextInput::make('use_reference')->label('Use reference (manual)')->maxLength(191),
                        TextInput::make('voucher_usage_id')->label('Voucher usage id (coupon)')->maxLength(191),
                    ])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitGrantStatus::Issued)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('consume', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->consumeGrant((string) $record->getKey(), array_filter($data), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['use_reference' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Use recorded')->success()->send();
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel reserved grant')
                    ->modalDescription('Restores held points and stock exactly once.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitGrantStatus::Reserved)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('cancel', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->cancelGrant((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Grant cancelled')->success()->send();
                    }),
                Action::make('record_recall')
                    ->label('Record recall')
                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->color('info')
                    ->modalHeading('Record manual recall')
                    ->modalDescription('Proof the handed-over benefit was taken back. Revocation of a manual grant requires this reference.')
                    ->schema([TextInput::make('recall_reference')->label('Recall reference')->required()->maxLength(191)])
                    ->visible(static function (Model $record): bool {
                        $evidence = $record->getAttribute('evidence');
                        $evidence = is_array($evidence) ? $evidence : [];

                        return $record->getAttribute('status') === RewardBenefitGrantStatus::Issued
                            && (string) $record->getAttribute('fulfillment_adapter') === 'manual'
                            && mb_trim((string) ($evidence['recall_reference'] ?? '')) === '';
                    })
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('recordRecall', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->recordGrantRecall((string) $record->getKey(), (string) $data['recall_reference'], 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['recall_reference' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Recall recorded')->success()->send();
                    }),
                Action::make('revoke')
                    ->label('Revoke unused')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Revoke unused grant')
                    ->modalDescription('Revokes only when unused (coupon usage blocks). Manual grants need a recorded recall reference on the grant evidence.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitGrantStatus::Issued)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('revoke', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->revokeGrant((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Grant revoked')->success()->send();
                    }),
                Action::make('expire')
                    ->label('Expire')
                    ->icon(Heroicon::OutlinedClock)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('Expire reserved grant')
                    ->modalDescription('Only for grants on expired catalog items; restores once and closes as expired.')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardBenefitGrantStatus::Reserved)
                    ->action(function (Model $record): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('expire', $record), 403);

                        try {
                            app(RewardBenefitAdminApi::class)->expireGrant((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()->title('Expiry refused')->body($exception->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Grant expired')->success()->send();
                    }),
            ]);
    }
}
