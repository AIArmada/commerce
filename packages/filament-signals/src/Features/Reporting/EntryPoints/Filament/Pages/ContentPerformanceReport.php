<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\ContentPerformanceReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

final class ContentPerformanceReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static ?string $navigationLabel = 'Content Performance';

    protected static ?string $navigationParentItem = SignalsNavigation::BEHAVIOR;

    protected static ?string $title = 'Content Performance';

    protected static ?string $slug = 'signals/content-performance';

    protected string $view = 'filament-signals::pages.content-performance-report';

    public static function savedReportType(): string
    {
        return 'content_performance';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.content_performance', 20);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.content_performance', true)
            && static::canAccess();
    }

    /**
     * @return array{paths:int,views:int,conversions:int,visitors:int,converted_visitors:int,conversion_rate:float,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function getSummary(): array
    {
        return app(ContentPerformanceReportRead::class)->summary(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
            $this->savedReportId !== '' ? $this->savedReportId : null,
        );
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(SignalEvent::contentPerformanceRows(
                $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
                $this->dateFrom,
                $this->dateTo,
                $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
                $this->savedReportId !== '' ? $this->savedReportId : null,
            ))
            ->defaultSort('views', 'desc')
            ->defaultKeySort(false)
            ->columns([
                TextColumn::make('trackedProperty.name')
                    ->label('Property')
                    ->toggleable(),
                TextColumn::make('content_breakdown_value')
                    ->label(app(ContentPerformanceReportRead::class)->getBreakdownLabel($this->savedReportId !== '' ? $this->savedReportId : null))
                    ->searchable(['path', 'source', 'medium', 'campaign', 'referrer']),
                TextColumn::make('content_path')
                    ->label('Path')
                    ->searchable(['path'])
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('content_url')
                    ->label('URL')
                    ->limit(60)
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->url(fn (SignalEvent $record): ?string => $this->safeReportUrl($record->content_url ?? null), shouldOpenInNewTab: true),
                TextColumn::make('views')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('conversions')
                    ->label($this->outcomesLabel())
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('revenue_minor')
                    ->label($this->monetaryValueLabel())
                    ->formatStateUsing(function (mixed $state, SignalEvent $record): string {
                        $trackedProperty = $record->getRelationValue('trackedProperty');

                        return $this->formatMoney((int) $state, $trackedProperty instanceof TrackedProperty ? $trackedProperty->currency : null);
                    })
                    ->sortable()
                    ->visible(fn (): bool => (bool) config('signals.features.monetary.enabled', true)),
                TextColumn::make('last_seen_at')
                    ->label('Last Seen')
                    ->formatStateUsing(fn (mixed $state): ?string => $this->formatAggregateTimestamp($state))
                    ->sortable(),
            ])
            ->emptyStateHeading('No content performance data recorded yet')
            ->emptyStateDescription('Paths and outcome performance will appear here once page views and primary outcomes start flowing through Signals.');
    }
}
