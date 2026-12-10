<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSavedSignalReportState;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use AIArmada\Signals\Tables\AcquisitionReportTableQuery;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Url;

final class AcquisitionReport extends ReportPage implements HasTable
{
    use InteractsWithSavedSignalReportState;
    use InteractsWithTable;

    #[Url]
    public string $attributionModel = '';

    #[Url]
    public string $savedReportId = '';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static ?string $navigationLabel = 'Acquisition';

    protected static ?string $title = 'Acquisition';

    protected static ?string $slug = 'signals/acquisition';

    protected string $view = 'filament-signals::pages.acquisition-report';

    public function mount(): void
    {
        $this->initializeDefaultDateRange();
        $this->sanitizeSavedReportState();
    }

    protected function savedReportType(): string
    {
        return 'acquisition';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.acquisition', 17);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.acquisition', true)
            && static::canAccess();
    }

    /**
     * @return array{attributed_events:int,visitors:int,conversions:int,campaigns:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function getSummary(): array
    {
        return app(AcquisitionReportRead::class)->summary(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
            $this->attributionModel,
            $this->savedReportId !== '' ? $this->savedReportId : null,
        );
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(app(AcquisitionReportTableQuery::class)->tableQuery(
                $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
                $this->dateFrom,
                $this->dateTo,
                $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
                $this->attributionModel,
                $this->savedReportId !== '' ? $this->savedReportId : null,
            ))
            ->defaultSort('visitors', 'desc')
            ->defaultKeySort(false)
            ->columns([
                TextColumn::make('trackedProperty.name')
                    ->label('Property')
                    ->toggleable(),
                TextColumn::make('acquisition_source')
                    ->label('Source')
                    ->badge(),
                TextColumn::make('acquisition_medium')
                    ->label('Medium')
                    ->badge(),
                TextColumn::make('acquisition_campaign')
                    ->label('Campaign')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $applySearch = app(AcquisitionReportTableQuery::class)->campaignSearch(
                            $this->attributionModel !== '' ? $this->attributionModel : null,
                            $this->savedReportId !== '' ? $this->savedReportId : null,
                        );

                        return $applySearch($query, $search);
                    }),
                TextColumn::make('acquisition_content')
                    ->label('Content')
                    ->searchable(['content'])
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('acquisition_term')
                    ->label('Term')
                    ->searchable(['term'])
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('acquisition_referrer')
                    ->label('Referrer')
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('events')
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
                    ->formatStateUsing(function (mixed $state, Model $record): string {
                        $property = $record->getRelationValue('trackedProperty');
                        $currency = $property instanceof Model ? $property->getAttribute('currency') : null;

                        return $this->formatMoney((int) $state, is_string($currency) ? $currency : null);
                    })
                    ->sortable()
                    ->visible(fn (): bool => (bool) config('signals.features.monetary.enabled', true)),
                TextColumn::make('last_seen_at')
                    ->label('Last Seen')
                    ->formatStateUsing(fn (mixed $state): ?string => $this->formatAggregateTimestamp($state))
                    ->sortable(),
            ])
            ->filters([
                Filter::make('exclude_bots')
                    ->label('Exclude Bots')
                    ->toggle()
                    ->default(true)
                    ->query(fn (Builder $query, array $data): Builder => ($data['isActive'] ?? false)
                        ? $query->whereDoesntHave('session', fn (Builder $q): Builder => $q->whereNotNull('identified_as_bot_at'))
                        : $query),
            ])
            ->emptyStateHeading('No acquisition data recorded yet')
            ->emptyStateDescription('Source, campaign, medium, and referrer data will appear here once traffic events are being collected.');
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->getDateRangeHeaderActions(
                app(TelemetryRead::class)->propertyOptions(),
                app(SegmentOptions::class)->getSegmentOptions(),
            ),
            Action::make('savedReport')
                ->label('Saved Report')
                ->icon(Heroicon::OutlinedBookmarkSquare)
                ->form([
                    Select::make('saved_report_id')
                        ->label('Saved Acquisition Report')
                        ->options(app(ReportConfiguration::class)->savedReportOptions('acquisition'))
                        ->default($this->savedReportId !== '' ? $this->savedReportId : null)
                        ->searchable(),
                ])
                ->action(function (array $data): void {
                    $this->savedReportId = is_string($data['saved_report_id'] ?? null)
                        ? $data['saved_report_id']
                        : '';

                    $this->sanitizeSavedReportState();
                }),
            Action::make('eventTouch')
                ->label('Event Touch')
                ->outlined()
                ->action(fn (): string => $this->attributionModel = SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT),
            Action::make('firstTouch')
                ->label('First Touch')
                ->outlined()
                ->action(fn (): string => $this->attributionModel = SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH),
            Action::make('lastTouch')
                ->label('Last Touch')
                ->outlined()
                ->action(fn (): string => $this->attributionModel = SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH),
        ];
    }
}
