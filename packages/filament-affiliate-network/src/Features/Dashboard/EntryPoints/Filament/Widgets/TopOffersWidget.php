<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Widgets;

use AIArmada\AffiliateNetwork\Data\OfferPerformanceMetrics;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\OfferMetricsQuery;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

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
            fn (): array => OwnerContext::withOwner(null, fn (): array => AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
                ->where('status', OfferStatus::Published)
                ->withSum(['links' => fn (Builder $query): Builder => $query->withoutGlobalScope(ScopesByBelongsToOwner::class)], 'clicks')
                ->orderByDesc('links_sum_clicks')
                ->limit(10)
                ->pluck('id')
                ->all()),
        );

        /** @var array<string, OfferPerformanceMetrics> $metricsById */
        $metricsById = OwnerContext::withOwner(null, function () use ($offerIds): array {
            if ($offerIds === []) {
                return [];
            }

            $offers = AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
                ->whereKey($offerIds)
                ->get()
                ->map(fn (AffiliateOffer $offer): OfferRecord => $offer->toRecord())
                ->all();

            return app(OfferMetricsQuery::class)->batch(array_values($offers));
        });

        return $table
            ->query(
                // Admin leaderboard: intentionally cross-tenant network-wide — explicit global context.
                OwnerContext::withOwner(
                    null,
                    fn (): Builder => AffiliateOffer::withoutGlobalScope(ScopesByBelongsToOwner::class)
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

                // Deliberately not sortable: the widget renders the cached
                // top-10-by-clicks, so column sorting would only reorder that
                // fixed set and mislead (e.g. "top by revenue" would exclude
                // the true revenue leaders outside the clicks top 10).
                Tables\Columns\TextColumn::make('links_sum_clicks')
                    ->label('Clicks')
                    ->numeric(),

                Tables\Columns\TextColumn::make('links_sum_conversions')
                    ->label('Conversions')
                    ->numeric(),

                Tables\Columns\TextColumn::make('links_sum_revenue')
                    ->label('Revenue')
                    ->formatStateUsing(fn ($state, AffiliateOffer $record): string => MoneyFormatter::formatMinor((int) ($state ?? 0), $record->currency ?? 'MYR')),

                Tables\Columns\TextColumn::make('rate_base_bp')
                    ->label('Commission')
                    ->formatStateUsing(fn (AffiliateOffer $record): string => $record->formattedRate()),

                Tables\Columns\TextColumn::make('epc')
                    ->label('EPC')
                    ->state(function (AffiliateOffer $record) use ($metricsById): string {
                        $metrics = $metricsById[(string) $record->getKey()] ?? null;

                        return $metrics === null
                            ? '—'
                            : MoneyFormatter::formatMinor((int) round($metrics->epcMinor), $metrics->currency);
                    }),

                Tables\Columns\TextColumn::make('conversion_rate')
                    ->label('Conv. Rate')
                    ->state(function (AffiliateOffer $record) use ($metricsById): string {
                        $metrics = $metricsById[(string) $record->getKey()] ?? null;

                        return $metrics === null
                            ? '—'
                            : number_format($metrics->conversionRate * 100, 2) . '%';
                    }),
            ])
            ->heading('Top Performing Offers')
            ->paginated(false);
    }
}
