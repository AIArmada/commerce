<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields;
use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerPresets;
use AIArmada\FilamentSignals\Features\Reporting\Support\ReportOperationsAccess;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Support\AnalyticsComparison;
use AIArmada\Signals\Support\AnalyticsExport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EventExplorer extends ReportPage
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Event Explorer';

    protected static ?string $navigationParentItem = SignalsNavigation::BEHAVIOR;

    protected static ?string $title = 'Event Explorer';

    protected static ?string $slug = 'signals/event-explorer';

    protected string $view = 'filament-signals::pages.event-explorer';

    /** @var array<string, mixed> */
    public array $explorerSettings = [];

    public bool $comparePreviousPeriod = false;

    #[Url]
    public string $preset = '';

    public function updatedSavedReportId(): void
    {
        $this->preset = '';
        parent::updatedSavedReportId();
    }

    public function metricDescription(): string
    {
        return ExplorerPresets::describe($this->settings());
    }

    public function presetDescription(): ?string
    {
        if ($this->savedReportId !== '' || ExplorerPresets::settings($this->preset) === null) {
            return null;
        }

        return ExplorerPresets::definitions()[$this->preset]['description'] ?? null;
    }

    public function showsCurrency(): bool
    {
        return ExplorerFields::isMonetarySettings($this->settings());
    }

    public static function savedReportType(): string
    {
        return 'event_explorer';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.event_explorer', 24);
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('guidedReport')
                ->label('Choose a guided report')
                ->schema([Select::make('preset')->label('Business question')->options(ExplorerPresets::availableOptions())->searchable()->required()])
                ->fillForm(['preset' => $this->preset])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $preset = $data['preset'] ?? null;
                    abort_unless(is_string($preset) && ExplorerPresets::settings($preset) !== null, 422);
                    $this->savedReportId = '';
                    $this->preset = $preset;
                    $this->explorerSettings = [];
                }),
            Action::make('comparePreviousPeriod')->label(fn (): string => $this->comparePreviousPeriod ? 'Hide comparison' : 'Compare previous period')->action(function (): void {
                abort_unless(static::canAccess(), 403);
                $this->comparePreviousPeriod = ! $this->comparePreviousPeriod;
            }),
            ActionGroup::make([
                Action::make('exportCsv')->label('Export CSV')->visible(fn (): bool => FilamentGate::allows(SignalPermission::ReportExport))->action(fn (): ?StreamedResponse => $this->export('csv')),
                Action::make('exportJson')->label('Export JSON')->visible(fn (): bool => FilamentGate::allows(SignalPermission::ReportExport))->action(fn (): ?StreamedResponse => $this->export('json')),
                Action::make('queueExport')
                    ->label('Queue complete export')
                    ->visible(fn (): bool => ReportOperations::canAccess())
                    ->schema([Select::make('format')->options(['csv' => 'CSV', 'json' => 'JSON'])->default('csv')->required()])
                    ->action(function (array $data): void {
                        abort_unless(static::canAccess() && ReportOperations::canAccess(), 403);
                        $requester = ReportOperationsAccess::authorize();

                        try {
                            $query = AnalyticsQuery::fromSettings($this->dateFrom, $this->dateTo, $this->trackedPropertyId ?: null, $this->signalSegmentId ?: null, $this->settings());
                            app(ReportExportRequest::class)->run($query, (string) $data['format'], $requester);
                        } catch (InvalidArgumentException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Export queued')->body('Open Report Exports and Schedules to check status and download.')->success()->send();
                    }),
                Action::make('reportOperations')->label('Export status')->visible(fn (): bool => ReportOperations::canAccess())->url(fn (): ?string => ReportOperations::canAccess() ? ReportOperations::getUrl() : null),
            ])->label('Exports')->button()->outlined(),
            Action::make('configureQuery')
                ->label('Configure query')
                ->schema(ExplorerFields::schema())
                ->fillForm(fn (): array => [...ExplorerFields::defaults(), ...$this->settings()])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $this->savedReportId = '';
                    $this->preset = '';
                    $this->explorerSettings = $data;
                }),
        ];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return app(ReportConfiguration::class)->savedReport(static::savedReportType(), $this->savedReportId)->settings ?? ExplorerPresets::settings($this->preset) ?? $this->explorerSettings;
    }

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string} */
    public function getResult(bool $previous = false): array
    {
        abort_unless(static::canAccess(), 403);

        try {
            $query = AnalyticsQuery::fromSettings($this->dateFrom, $this->dateTo, $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $this->settings());

            return app(AnalyticsRead::class)->query($previous ? $query->previousPeriod() : $query);
        } catch (InvalidArgumentException $exception) {
            return ['rows' => [], 'truncated' => false, 'currency' => null, 'error' => $exception->getMessage()];
        }
    }

    /**
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string}  $current
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string}  $previous
     * @return array{delta: int, drivers: list<array{dimensions: array<string, string|null>, current: int, previous: int, delta: int}>}|null
     */
    public function comparison(array $current, array $previous): ?array
    {
        abort_unless(static::canAccess(), 403);

        try {
            $query = AnalyticsQuery::fromSettings($this->dateFrom, $this->dateTo, $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $this->settings());

            return AnalyticsComparison::summarize($query, $current, $previous);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function export(string $format): ?StreamedResponse
    {
        abort_unless(static::canAccess() && FilamentGate::allows(SignalPermission::ReportExport), 403);
        $result = $this->getResult();

        if (isset($result['error'])) {
            Notification::make()->title($result['error'])->danger()->send();

            return null;
        }

        if ($result['truncated']) {
            Notification::make()
                ->title('Refine the query before exporting a complete result.')
                ->body('The result exceeds the configured group limit.')
                ->warning()
                ->send();

            return null;
        }

        return response()->streamDownload(static function () use ($result, $format): void {
            foreach (AnalyticsExport::chunks($result, $format) as $chunk) {
                echo $chunk;
            }
        }, 'signals-explorer.' . $format, ['Content-Type' => $format === 'json' ? 'application/json' : 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
