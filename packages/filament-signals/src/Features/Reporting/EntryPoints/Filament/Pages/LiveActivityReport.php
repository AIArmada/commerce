<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\LiveActivityReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;

final class LiveActivityReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    /** @var list<int> */
    public const array LIVE_WINDOW_OPTIONS = [1, 5, 15, 30];

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?string $navigationLabel = 'Live Activity';

    protected static ?string $navigationParentItem = SignalsNavigation::OVERVIEW;

    protected static ?string $title = 'Live Activity';

    protected static ?string $slug = 'signals/live-activity';

    protected string $view = 'filament-signals::pages.live-activity-report';

    #[Url]
    public int $liveWindowMinutes = 5;

    public bool $livePolling = true;

    public static function savedReportType(): string
    {
        return 'live_activity';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.live_activity', 21);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.live_activity', true)
            && static::canAccess();
    }

    public function updatedLiveWindowMinutes(): void
    {
        $this->liveWindowMinutes = $this->sanitizedLiveWindowMinutes();
    }

    public function setLiveWindowMinutes(int $minutes): void
    {
        abort_unless(static::canAccess(), 403);
        $this->liveWindowMinutes = in_array($minutes, self::LIVE_WINDOW_OPTIONS, true) ? $minutes : 5;
    }

    public function toggleLivePolling(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->livePolling = ! $this->livePolling;
    }

    /**
     * @return array{
     *     window_minutes:int,
     *     as_of:string,
     *     since:string,
     *     active_visitors:int,
     *     active_sessions:int,
     *     active_pages:int,
     *     events:int,
     *     page_views:int,
     *     avg_duration_milliseconds:int,
     *     avg_active_duration_milliseconds:int,
     *     pages:list<array{tracked_property_id:string,path:string,visitors:int,sessions:int,avg_duration_milliseconds:int,avg_active_duration_milliseconds:int,last_occurred_at:string|null}>,
     *     flows:list<array{tracked_property_id:string,entry_path:string,current_path:string,visitors:int,avg_duration_milliseconds:int,avg_active_duration_milliseconds:int}>,
     *     suppressed:bool
     * }
     */
    public function getLiveVisitors(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(LiveActivityReportRead::class)->liveVisitors(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->sanitizedLiveWindowMinutes(),
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
        );
    }

    public function sessionExplorerUrl(): ?string
    {
        abort_unless(static::canAccess(), 403);

        if (! SessionExplorer::canAccess()) {
            return null;
        }

        $today = CarbonImmutable::now()->toDateString();

        return SessionExplorer::getUrl([
            'trackedPropertyId' => $this->trackedPropertyId,
            'signalSegmentId' => $this->signalSegmentId,
            'dateFrom' => $today,
            'dateTo' => $today,
        ]);
    }

    /**
     * @return array{events:int,page_views:int,conversions:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function getSummary(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(LiveActivityReportRead::class)->summary(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
        );
    }

    private function sanitizedLiveWindowMinutes(): int
    {
        return in_array($this->liveWindowMinutes, self::LIVE_WINDOW_OPTIONS, true)
            ? $this->liveWindowMinutes
            : 5;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(SignalEvent::liveActivityRows(
                $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
                $this->dateFrom,
                $this->dateTo,
                $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
            ))
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('When')
                    ->formatStateUsing(fn (mixed $state): ?string => $this->formatAggregateTimestamp($state))
                    ->sortable(),
                TextColumn::make('trackedProperty.name')
                    ->label('Property')
                    ->toggleable(),
                TextColumn::make('event_name')
                    ->badge()
                    ->searchable(),
                TextColumn::make('event_category')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('path')
                    ->label('Path')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('revenue_minor')
                    ->label($this->monetaryValueLabel())
                    ->formatStateUsing(fn (mixed $state, SignalEvent $record): string => $this->formatMoney((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => (bool) config('signals.features.monetary.enabled', true)),
                TextColumn::make('session.device_type')
                    ->label('Device')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst((string) ($state ?? '')))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.browser')
                    ->label('Browser')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.browser_version')
                    ->label('Browser Version')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.os')
                    ->label('OS')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.os_version')
                    ->label('OS Version')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.device_brand')
                    ->label('Brand')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.device_model')
                    ->label('Model')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.country_code')
                    ->label('Country')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('session.country_source')
                    ->label('Country Source')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->emptyStateHeading('No live activity recorded yet')
            ->emptyStateDescription('Recent events will appear here as soon as Signals starts capturing traffic and outcomes.');
    }
}
