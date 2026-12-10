<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Widgets;

use AIArmada\AffiliateNetwork\Data\OfferPerformanceMetrics;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class TopOffersWidget extends BaseWidget
{
    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return NetworkAdminAccess::allows();
    }

    protected int | string | array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        /** @var array<int, string> $offerIds */
        $offerIds = OwnerCache::remember(
            null,
            'affiliate-network.top-offer-ids',
            now()->addSeconds(30),
            fn (): array => app(CatalogApi::class)->topPublishedOfferIdsByClicks(),
        );

        /** @var array<string, OfferPerformanceMetrics> $metricsById */
        $metricsById = OwnerContext::withOwner(
            null,
            fn (): array => app(CatalogApi::class)->offerMetricsBatch(array_values($offerIds)),
        );

        /** @var class-string<Model> $model */
        $model = ModelClassGuard::assertModelClass(app(CatalogApi::class)->offerModelClass());

        return $table
            ->query(
                OwnerContext::withOwner(
                    null,
                    fn (): Builder => $model::query()
                        ->withoutGlobalScope(ScopesByBelongsToOwner::class)
                        ->whereKey($offerIds)
                        ->where('status', OfferStatus::Published)
                        ->with([
                            'site' => fn ($query) => $query->withoutGlobalScope(OwnerScope::class),
                        ])
                        ->withSum(['links' => fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)], 'clicks')
                        ->withSum(['links' => fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)], 'conversions')
                        ->withSum(['links' => fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)], 'revenue')
                        ->orderByDesc('links_sum_clicks')
                )
            )
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Offer')
                    ->searchable(),

                Tables\Columns\TextColumn::make('site.name')
                    ->label('Site'),

                Tables\Columns\TextColumn::make('links_sum_clicks')
                    ->label('Clicks')
                    ->numeric(),

                Tables\Columns\TextColumn::make('links_sum_conversions')
                    ->label('Conversions')
                    ->numeric(),

                Tables\Columns\TextColumn::make('links_sum_revenue')
                    ->label('Revenue')
                    ->formatStateUsing(fn ($state, Model $record): string => MoneyFormatter::formatMinor((int) ($state ?? 0), (string) ($record->getAttribute('currency') ?? 'MYR'))),

                Tables\Columns\TextColumn::make('rate_base_bp')
                    ->label('Commission')
                    ->formatStateUsing(fn (Model $record): string => self::formattedRate($record)),

                Tables\Columns\TextColumn::make('epc')
                    ->label('EPC')
                    ->state(function (Model $record) use ($metricsById): string {
                        $metrics = $metricsById[(string) $record->getKey()] ?? null;

                        return $metrics === null
                            ? '—'
                            : MoneyFormatter::formatMinor((int) round($metrics->epcMinor), $metrics->currency);
                    }),

                Tables\Columns\TextColumn::make('conversion_rate')
                    ->label('Conv. Rate')
                    ->state(function (Model $record) use ($metricsById): string {
                        $metrics = $metricsById[(string) $record->getKey()] ?? null;

                        return $metrics === null
                            ? '—'
                            : number_format($metrics->conversionRate * 100, 2) . '%';
                    }),
            ])
            ->heading('Top Performing Offers')
            ->paginated(false);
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
}
