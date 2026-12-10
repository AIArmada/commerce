<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\Tables;

use AIArmada\AffiliateNetwork\Data\OfferSource;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use Filament\Actions;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class AffiliateOffersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('site.name')
                    ->label('Site')
                    ->sortable(),

                TextColumn::make('category.name')
                    ->label('Category')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (OfferStatus | string $state): string => $state instanceof OfferStatus ? $state->color() : (OfferStatus::tryFrom((string) $state)?->color() ?? 'gray')),

                TextColumn::make('rate_base_bp')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => self::formattedRate($record))
                    ->sortable(),

                TextColumn::make('network_fee_bp')
                    ->label('Fee (bp)')
                    ->placeholder('default')
                    ->numeric()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('locking_days')
                    ->label('Locking (d)')
                    ->numeric()
                    ->placeholder('site default')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('epc')
                    ->label('EPC')
                    ->state(function (Model $record): string {
                        $metrics = app(CatalogApi::class)->offerMetrics((string) $record->getKey());

                        return MoneyFormatter::formatMinor((int) round($metrics->epcMinor), $metrics->currency);
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('conversion_rate')
                    ->label('Conv. rate')
                    ->state(fn (Model $record): string => number_format(app(CatalogApi::class)->offerMetrics((string) $record->getKey())->conversionRate * 100, 2) . '%')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('reversal_rate')
                    ->label('Reversal rate')
                    ->state(fn (Model $record): string => number_format(app(CatalogApi::class)->offerMetrics((string) $record->getKey())->reversalRate * 100, 2) . '%')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('source')
                    ->label('Source')
                    ->badge()
                    ->formatStateUsing(fn (OfferSource | string $state): string => $state instanceof OfferSource ? $state->label() : (OfferSource::tryFrom((string) $state)?->label() ?? (string) $state))
                    ->color(fn (OfferSource | string $state): string => $state instanceof OfferSource ? $state->color() : (OfferSource::tryFrom((string) $state)?->color() ?? 'gray'))
                    ->toggleable(),

                IconColumn::make('is_featured')
                    ->label('Featured')
                    ->boolean()
                    ->toggleable(),

                TextColumn::make('visibility')
                    ->badge()
                    ->color(fn (OfferVisibility | string $state): string => $state instanceof OfferVisibility ? $state->color() : (OfferVisibility::tryFrom((string) $state)?->color() ?? 'gray'))
                    ->toggleable(),

                TextColumn::make('applications_count')
                    ->label('Applications')
                    ->counts('applications')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(self::statusOptions()),

                SelectFilter::make('visibility')
                    ->options(self::visibilityOptions()),

                SelectFilter::make('site_id')
                    ->label('Site')
                    ->relationship('site', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutGlobalScope(OwnerScope::class)),

                TernaryFilter::make('is_featured')
                    ->label('Featured'),
            ])
            ->actions([
                Actions\EditAction::make(),
                Actions\Action::make('activate')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') !== OfferStatus::Published)
                    ->disabled(fn (Model $record): bool => ! self::isSiteVerified((string) $record->getAttribute('site_id')))
                    ->tooltip(fn (Model $record): ?string => self::isSiteVerified((string) $record->getAttribute('site_id'))
                        ? null
                        : 'Verify the site before publishing its offers.')
                    ->action(function (Model $record): void {
                        self::withOfferOwner($record, fn (): mixed => app(CatalogApi::class)->publishOffer((string) $record->getKey()));
                    }),
                Actions\Action::make('pause')
                    ->icon('heroicon-o-pause')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === OfferStatus::Published)
                    ->action(function (Model $record): void {
                        self::withOfferOwner($record, fn (): mixed => app(CatalogApi::class)->archiveOffer((string) $record->getKey()));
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

        foreach (OfferStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function visibilityOptions(): array
    {
        $options = [];

        foreach (OfferVisibility::cases() as $visibility) {
            $options[$visibility->value] = $visibility->label();
        }

        return $options;
    }

    private static function isSiteVerified(string $siteId): bool
    {
        return app(SitesApi::class)->isVerified($siteId);
    }

    private static function formattedRate(Model $record): string
    {
        if ($record->getAttribute('rate_fixed_minor') !== null) {
            return MoneyFormatter::formatMinor(
                (int) $record->getAttribute('rate_fixed_minor'),
                (string) ($record->getAttribute('currency') ?? 'MYR'),
            );
        }

        if ($record->getAttribute('rate_base_bp') === null) {
            return '—';
        }

        return number_format(((int) $record->getAttribute('rate_base_bp')) / 100, 2) . '%';
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private static function withOfferOwner(Model $record, callable $callback): mixed
    {
        $siteId = (string) $record->getAttribute('site_id');
        $site = app(SitesApi::class)->findByIdUnscoped($siteId);

        if ($site === null) {
            throw (new ModelNotFoundException)->setModel(ModelClassGuard::assertModelClass(app(SitesApi::class)->siteModelClass()), [$siteId]);
        }

        $owner = OwnerContext::fromTypeAndId($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, $callback);
    }
}
