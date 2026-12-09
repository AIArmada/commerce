<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardFraudResource\Tables;

use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardAdminApi;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RewardFraudTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('component')->badge(),
                TextColumn::make('recipient_label')
                    ->label('Recipient')
                    ->state(fn (Model $record): string => RewardAdminPresenter::recipientLabelFor($record)),
                TextColumn::make('status')->badge(),
                TextColumn::make('fraud_status')
                    ->label('Fraud')
                    ->badge()
                    ->state(fn (Model $record): string => self::fraudStatusFor($record)),
                TextColumn::make('source_business_key')->label('Source key')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('held_at')->dateTime(),
                TextColumn::make('pending_review_at')->dateTime(),
            ])
            ->filters([
                SelectFilter::make('component')->options([
                    'recognition' => 'Recognition',
                    'points' => 'Points',
                    'badge' => 'Badge',
                    'cash' => 'Cash',
                    'benefit' => 'Benefit',
                ]),
            ])
            ->recordActions([
                Action::make('dismiss')
                    ->label('Dismiss fraud')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Dismiss fraud suspicion')
                    ->modalDescription('Dismissal records reason/actor/time evidence. It is NOT award approval and clears no financial hold by itself.')
                    ->schema([Textarea::make('reason')->label('Dismissal reason')->required()->maxLength(2000)->rows(3)])
                    ->visible(fn (Model $record): bool => self::fraudStatusFor($record) !== RewardSourceFraudStatus::Clear->value
                        && RewardAdminPresenter::canStewardFraud())
                    ->action(function (Model $record, array $data): void {
                        $staff = RewardAdminPresenter::staffActor();
                        abort_unless($staff !== null, 403);
                        abort_unless(RewardAdminPresenter::canStewardFraud(), 403);

                        try {
                            app(RewardAwardAdminApi::class)->dismissFraud((string) $record->getKey(), 'user', (string) $staff->getAuthIdentifier(), RewardAdminPresenter::staffRole(), (string) $data['reason']);
                        } catch (InvalidArgumentException $exception) {
                            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
                        }

                        Notification::make()->title('Fraud suspicion dismissed')->success()->send();
                    }),
            ]);
    }

    private static function fraudStatusFor(Model $record): string
    {
        $key = (string) $record->getAttribute('source_business_key');

        return app(RewardAdminLookupCache::class)->fraudStatus(
            $key,
            static fn (): ?string => app(RewardSourceFactReader::class)->readMany([$key])[$key]?->fraudStatus->value,
        ) ?? 'unknown';
    }
}
