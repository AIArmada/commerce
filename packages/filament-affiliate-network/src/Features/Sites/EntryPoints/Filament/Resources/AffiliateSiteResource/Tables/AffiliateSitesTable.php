<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\Tables;

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesWriteApi;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Actions\SyncSiteCatalog;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class AffiliateSitesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('domain')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (SiteStatus | string $state): string => $state instanceof SiteStatus ? $state->label() : (SiteStatus::tryFrom((string) $state)?->label() ?? (string) $state))
                    ->color(fn (SiteStatus | string $state): string => $state instanceof SiteStatus ? $state->color() : (SiteStatus::tryFrom((string) $state)?->color() ?? 'gray')),

                TextColumn::make('offers_count')
                    ->label('Offers')
                    ->counts('offers')
                    ->sortable(),

                TextColumn::make('default_locking_days')
                    ->label('Locking (days)')
                    ->numeric()
                    ->toggleable(),

                TextColumn::make('prepaid_balance_minor')
                    ->label('Prepaid balance')
                    ->formatStateUsing(fn (Model $record): ?string => $record->getAttribute('prepaid_balance_minor') === null
                        ? null
                        : MoneyFormatter::formatMinor((int) $record->getAttribute('prepaid_balance_minor'), self::currency($record)))
                    ->placeholder('Postpaid')
                    ->toggleable(),

                TextColumn::make('verified_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(self::statusOptions()),
            ])
            ->actions([
                Actions\EditAction::make(),
                SyncSiteCatalog::make(),
                Actions\Action::make('verify')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::status($record) === SiteStatus::Pending)
                    ->action(function (Model $record): void {
                        self::withSiteOwner($record, fn (): mixed => app(SitesApi::class)->verifySite((string) $record->getKey()));
                    }),
                Actions\Action::make('verify_strategy')
                    ->label('Verify by Strategy')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->visible(fn (Model $record): bool => self::status($record) === SiteStatus::Pending)
                    ->form([
                        Select::make('method')
                            ->label('Verification strategy')
                            ->options([
                                'dns' => 'DNS',
                                'meta_tag' => 'Meta tag',
                                'file' => 'File',
                            ])
                            ->required(),
                    ])
                    ->action(function (Model $record, array $data): void {
                        try {
                            self::withSiteOwner($record, fn (): mixed => app(SitesApi::class)->verifySiteByStrategy((string) $record->getKey(), (string) $data['method']));

                            Notification::make()
                                ->title('Site verified')
                                ->success()
                                ->send();
                        } catch (RuntimeException $exception) {
                            Notification::make()
                                ->title('Verification failed')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Actions\Action::make('adjust_prepaid')
                    ->label('Adjust Prepaid Balance')
                    ->icon('heroicon-o-banknotes')
                    ->color('info')
                    ->form([
                        TextInput::make('delta_minor')
                            ->label('Balance delta (minor)')
                            ->rule('integer')
                            ->required()
                            ->helperText('Positive to top up, negative to debit.'),
                    ])
                    ->action(function (Model $record, array $data): void {
                        $balance = app(SitesWriteApi::class)->adjustPrepaidBalance((string) $record->getKey(), (int) $data['delta_minor']);

                        Notification::make()
                            ->title('Prepaid balance adjusted')
                            ->body(MoneyFormatter::formatMinor($balance, self::currency($record)))
                            ->success()
                            ->send();
                    }),
                Actions\Action::make('rotate_catalog_token')
                    ->label('Rotate Catalog Token')
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::isVerified($record))
                    ->action(function (Model $record): void {
                        $token = self::withSiteOwner($record, fn (): string => app(SitesApi::class)->rotateCatalogToken((string) $record->getKey()));

                        Notification::make()
                            ->title('New catalog token')
                            ->body($token)
                            ->persistent()
                            ->send();
                    }),
                Actions\Action::make('reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::status($record) === SiteStatus::Pending)
                    ->action(function (Model $record): void {
                        self::withSiteOwner($record, fn (): mixed => app(SitesApi::class)->rejectSite((string) $record->getKey()));
                    }),
                Actions\Action::make('suspend')
                    ->icon('heroicon-o-pause')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::isVerified($record))
                    ->action(function (Model $record): void {
                        self::withSiteOwner($record, fn (): mixed => app(SitesApi::class)->suspendSite((string) $record->getKey()));
                    }),
                Actions\Action::make('reinstate')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => self::status($record) === SiteStatus::Suspended)
                    ->action(function (Model $record): void {
                        self::withSiteOwner($record, fn (): mixed => app(SitesApi::class)->reinstateSite((string) $record->getKey()));
                    }),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function statusOptions(): array
    {
        $options = [];

        foreach (SiteStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    private static function status(Model $record): ?SiteStatus
    {
        $status = $record->getAttribute('status');

        return $status instanceof SiteStatus ? $status : SiteStatus::tryFrom((string) $status);
    }

    private static function isVerified(Model $record): bool
    {
        return self::status($record) === SiteStatus::Verified && $record->getAttribute('verified_at') !== null;
    }

    private static function currency(Model $record): string
    {
        $currency = $record->getAttribute('budget_currency');

        if (is_string($currency) && mb_trim($currency) !== '') {
            return mb_strtoupper($currency);
        }

        return mb_strtoupper((string) config('affiliate-network.currency.default', 'MYR'));
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private static function withSiteOwner(Model $record, callable $callback): mixed
    {
        $ownerType = $record->getAttribute('owner_type');
        $ownerId = $record->getAttribute('owner_id');
        $owner = OwnerContext::fromTypeAndId(
            is_string($ownerType) ? $ownerType : null,
            is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
        );

        return OwnerContext::withOwner($owner, $callback);
    }
}
