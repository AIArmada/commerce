<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\JourneyReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class JourneyReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Journeys';

    protected static ?string $navigationParentItem = SignalsNavigation::BEHAVIOR;

    protected static ?string $title = 'Journeys';

    protected static ?string $slug = 'signals/journeys';

    protected string $view = 'filament-signals::pages.journey-report';

    public static function savedReportType(): string
    {
        return 'journey';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.journeys', 18);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.journeys', true)
            && static::canAccess();
    }

    /**
     * @return array{sessions:int,unique_entry_paths:int,unique_exit_paths:int,bounced_sessions:int,avg_duration_seconds:float}
     */
    public function getSummary(): array
    {
        return app(JourneyReportRead::class)->summary(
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
            ->query(SignalSession::journeyRows(
                $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
                $this->dateFrom,
                $this->dateTo,
                $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
                $this->savedReportId !== '' ? $this->savedReportId : null,
            ))
            ->defaultSort('sessions', 'desc')
            ->defaultKeySort(false)
            ->columns([
                TextColumn::make('trackedProperty.name')
                    ->label('Property')
                    ->toggleable(),
                TextColumn::make('journey_breakdown_value')
                    ->label(app(JourneyReportRead::class)->getBreakdownLabel($this->savedReportId !== '' ? $this->savedReportId : null))
                    ->formatStateUsing(function (mixed $state, mixed $record): string {
                        if (($record->journey_breakdown_label ?? null) === 'Path Pair') {
                            return sprintf('%s -> %s', (string) ($record->journey_entry_path ?? '(unknown)'), (string) ($record->journey_exit_path ?? '(unknown)'));
                        }

                        return (string) $state;
                    })
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->applyBreakdownSearch($query, $search)),
                TextColumn::make('sessions')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('bounced_sessions')
                    ->label('Bounces')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('avg_duration_seconds')
                    ->label('Avg Duration')
                    ->formatStateUsing(fn (mixed $state): string => number_format((float) $state, 0) . 's')
                    ->sortable(),
                TextColumn::make('last_started_at')
                    ->label('Last Started')
                    ->formatStateUsing(fn (mixed $state): ?string => $this->formatAggregateTimestamp($state))
                    ->sortable(),
            ])
            ->emptyStateHeading(fn (): string => filled($this->tableSearch) ? 'No journeys match this search' : 'No journeys recorded yet')
            ->emptyStateDescription(fn (): string => filled($this->tableSearch)
                ? 'Try a different path, country, device, browser, operating system, or campaign value.'
                : 'Entry and exit paths will appear here once sessions start collecting navigation data.');
    }

    private function applyBreakdownSearch(Builder $query, string $search): Builder
    {
        $savedReport = app(ReportConfiguration::class)->savedReport(
            'journey',
            $this->savedReportId !== '' ? $this->savedReportId : null,
        );
        $dimension = SavedSignalReportDefinition::journeyBreakdownDimension($savedReport?->settings);
        $pattern = LikeSearch::contains($search);

        if ($dimension === 'path_pair') {
            return $query->where(fn (Builder $grouped): Builder => $grouped
                ->whereLike('entry_path', $pattern)
                ->orWhereLike('exit_path', $pattern));
        }

        $column = match ($dimension) {
            'entry_path' => 'entry_path',
            'exit_path' => 'exit_path',
            'country' => 'country_code',
            'device_type' => 'device_type',
            'browser' => 'browser',
            'os' => 'os',
            'utm_source' => 'utm_source',
            'utm_medium' => 'utm_medium',
            'utm_campaign' => 'utm_campaign',
            default => 'entry_path',
        };

        return $query->whereLike($column, $pattern);
    }
}
