<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

final class AcquisitionReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    #[Url]
    public string $attributionModel = '';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static ?string $navigationLabel = 'Acquisition';

    protected static ?string $navigationParentItem = SignalsNavigation::AUDIENCE;

    protected static ?string $title = 'Acquisition';

    protected static ?string $slug = 'signals/acquisition';

    protected string $view = 'filament-signals::pages.acquisition-report';

    public function mount(): void
    {
        parent::mount();

        $this->sanitizeAttributionModel();
    }

    public function updatedAttributionModel(): void
    {
        $this->sanitizeAttributionModel();
        $this->refreshSignalsTable();
    }

    private function sanitizeAttributionModel(): void
    {
        if ($this->attributionModel !== '' && ! array_key_exists($this->attributionModel, SavedSignalReportDefinition::attributionModelOptions())) {
            $this->attributionModel = '';
        }
    }

    public function getSubheading(): string
    {
        return parent::getSubheading() . ' · ' . $this->attributionModelLabel();
    }

    public function attributionModelLabel(): string
    {
        $model = $this->attributionModel;

        if ($model === '' && $this->savedReportId !== '') {
            $savedReport = app(ReportConfiguration::class)->savedReport('acquisition', $this->savedReportId);
            $model = SavedSignalReportDefinition::attributionModel($savedReport?->settings);
        }

        $options = SavedSignalReportDefinition::attributionModelOptions();

        return ($options[$model !== '' ? $model : SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT] ?? 'Event Touch') . ' attribution';
    }

    private function selectAttributionModel(string $model): void
    {
        abort_unless(static::canAccess(), 403);
        $this->attributionModel = $model;
        $this->refreshSignalsTable();
    }

    public static function savedReportType(): string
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
            ->query(SignalEvent::acquisitionRows(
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
                    ->searchable(query: fn (Builder $query, string $search): Builder => SignalEvent::applyAcquisitionCampaignSearch(
                        $query,
                        $search,
                        $this->attributionModel !== '' ? $this->attributionModel : null,
                        $this->savedReportId !== '' ? $this->savedReportId : null,
                    )),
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
                    ->formatStateUsing(fn (mixed $state): string => $this->formatCredit($state))
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('conversions')
                    ->label($this->outcomesLabel())
                    ->formatStateUsing(fn (mixed $state): string => $this->formatCredit($state))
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
            ->filters([
                Filter::make('exclude_bots')
                    ->label('Exclude Bots')
                    ->toggle()
                    ->default(true)
                    ->query(fn (Builder $query, array $data): Builder => ($data['isActive'] ?? false)
                        ? $query->whereDoesntHave('session', fn (Builder $q): Builder => $q->whereNotNull('identified_as_bot_at'))
                        : $query),
            ])
            ->emptyStateHeading(fn (): string => filled($this->tableSearch) ? 'No acquisition rows match this search' : 'No acquisition data recorded yet')
            ->emptyStateDescription(fn (): string => filled($this->tableSearch)
                ? 'Try a different source, campaign, medium, or referrer value.'
                : 'Source, campaign, medium, and referrer data will appear here once traffic events are being collected.');
    }

    private function formatCredit(mixed $state): string
    {
        return mb_rtrim(mb_rtrim(number_format((float) $state, 6, '.', ','), '0'), '.');
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            ActionGroup::make([
                Action::make('eventTouch')
                    ->label('Event Touch')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_EVENT)),
                Action::make('firstTouch')
                    ->label('First Touch')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH)),
                Action::make('lastTouch')
                    ->label('Last Touch')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH)),
                Action::make('lastNonDirect')
                    ->label('Last Non-Direct Touch')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_NON_DIRECT)),
                Action::make('linear')
                    ->label('Linear')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_LINEAR)),
                Action::make('timeDecay')
                    ->label('Time Decay')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_TIME_DECAY)),
                Action::make('positionBased')
                    ->label('Position Based')
                    ->outlined()
                    ->action(fn () => $this->selectAttributionModel(SavedSignalReportDefinition::ATTRIBUTION_MODEL_POSITION)),
            ])->label('Attribution')->button()->outlined(),
        ];
    }
}
