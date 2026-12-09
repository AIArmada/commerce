<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardRecoveryResource\Tables;

use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Enums\RewardRecoveryStatus;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardAdminApi;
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

class RewardRecoveriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('opened_at', 'desc')
            ->columns([
                TextColumn::make('recovery_key')->label('Case')->searchable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('value')
                    ->state(static function (Model $record): string {
                        $amountMinor = $record->getAttribute('amount_minor');

                        if ($amountMinor !== null) {
                            return (string) $amountMinor . ' ' . (string) $record->getAttribute('currency');
                        }

                        $points = $record->getAttribute('points');

                        return $points !== null ? ((string) $points . ' ' . (string) $record->getAttribute('unit')) : 'benefit unit';
                    }),
                TextColumn::make('opened_at')->dateTime(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['open' => 'Open', 'settled' => 'Settled', 'written_off' => 'Written off']),
                SelectFilter::make('kind')->options(['receivable' => 'Receivable', 'adjustment' => 'Adjustment', 'dispute' => 'Dispute']),
            ])
            ->recordActions([
                Action::make('settle')
                    ->label('Settle')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Settle recovery')
                    ->modalDescription('Settlement requires proof that value actually returned. Settled cash replenishes the program budget.')
                    ->schema([TextInput::make('recovery_proof')->label('Recovery proof reference')->required()->maxLength(191)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardRecoveryStatus::Open)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('settle', $record), 403);

                        try {
                            app(RewardAwardAdminApi::class)->settleRecovery((string) $record->getKey(), ['recovery_proof' => (string) $data['recovery_proof']], 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole());
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['recovery_proof' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Recovery settled')->success()->send();
                    }),
                Action::make('write_off')
                    ->label('Write off')
                    ->icon(Heroicon::OutlinedDocumentMinus)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Write off recovery')
                    ->modalDescription('Closes the case without pretending value returned. No budget movement.')
                    ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === RewardRecoveryStatus::Open)
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless($staff instanceof Authorizable && Gate::forUser($staff)->allows('writeOff', $record), 403);

                        try {
                            app(RewardAwardAdminApi::class)->writeOffRecovery((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Recovery written off')->success()->send();
                    }),
            ]);
    }
}
