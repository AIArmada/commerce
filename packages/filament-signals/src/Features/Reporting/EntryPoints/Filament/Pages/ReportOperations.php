<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\FormatsSignalsReportValues;
use AIArmada\FilamentSignals\Features\Reporting\Support\ReportOperationsAccess;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleAdministration;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleRead;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportOperations extends Page
{
    use FormatsSignalsReportValues;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static ?string $navigationParentItem = SignalsNavigation::OPERATIONS;

    protected static ?string $title = 'Report Exports and Schedules';

    protected static ?string $slug = 'signals/report-operations';

    protected string $view = 'filament-signals::pages.report-operations';

    public static function canAccess(): bool
    {
        return (bool) config('filament-signals.features.report_operations', true) && ReportOperationsAccess::canExport();
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.report_operations', 29);
    }

    public function canSchedule(): bool
    {
        return static::canAccess() && ReportOperationsAccess::canSchedule();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshReports')->label('Refresh status')->action(function (): void {
                abort_unless(static::canAccess(), 403);
            }),
            Action::make('exportReport')->label('Export saved report')
                ->modalDescription('Use the saved property, segment and settings with the dates below. Temporary changes on a report page are not included.')
                ->schema(function (array $arguments): array {
                    $range = app(SignalsReportStateSanitizer::class)->sanitizeDateRange(
                        is_string($arguments['from'] ?? null) ? $arguments['from'] : null,
                        is_string($arguments['until'] ?? null) ? $arguments['until'] : null,
                    );

                    return [
                        $this->reportPicker($arguments['report'] ?? null),
                        DatePicker::make('from')->required()->default($range['from']),
                        DatePicker::make('until')->label('To')->required()->afterOrEqual('from')->default($range['to']),
                        Select::make('format')->options(['csv' => 'CSV', 'json' => 'JSON'])->default('csv')->required(),
                    ];
                })
                ->modalSubmitActionLabel('Queue export')
                ->action(function (array $data): void {
                    $requester = ReportOperationsAccess::authorize();

                    try {
                        app(ReportExportRequest::class)->saved((string) $data['report_id'], (string) $data['from'], (string) $data['until'], null, null, (string) $data['format'], $requester);
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();

                        return;
                    } catch (ModelNotFoundException) {
                        Notification::make()->title('The selected report is unavailable.')->danger()->send();

                        return;
                    }

                    Notification::make()->title('Export queued')->body('Refresh status to check when your download is ready.')->success()->send();
                }),
            Action::make('scheduleReport')->label('Schedule saved report')
                ->modalDescription('Each run uses the saved report settings and the previous complete day or week in the property’s time zone.')
                ->modalSubmitActionLabel('Schedule report')
                ->visible(fn (): bool => $this->canSchedule())
                ->schema(function (array $arguments): array {
                    $schema = [
                        $this->reportPicker($arguments['report'] ?? null),
                        Select::make('cadence')->options(['daily' => 'Daily', 'weekly' => 'Weekly'])->default('daily')->required(),
                        Select::make('format')->options(['csv' => 'CSV', 'json' => 'JSON'])->default('csv')->required(),
                    ];

                    $channels = $this->channelOptions();

                    if ($channels !== []) {
                        $schema[] = Select::make('channel')->label('Optional notification channel')->options($channels);
                        $schema[] = TextInput::make('destination')->label('Named notification destination')->maxLength(64)->helperText('Use an authorized, configured destination key. Leave channel and destination empty for in-panel download only.');
                    }

                    return $schema;
                })
                ->action(function (array $data): void {
                    abort_unless($this->canSchedule(), 403);
                    $requester = ReportOperationsAccess::authorize(schedule: true);
                    $reportId = $data['report_id'] ?? null;
                    abort_unless(is_string($reportId) && Str::isUuid($reportId), 422);

                    try {
                        app(ReportScheduleAdministration::class)->create(
                            $requester,
                            $reportId,
                            (string) $data['cadence'],
                            (string) $data['format'],
                            filled($data['channel'] ?? null) ? (string) $data['channel'] : null,
                            filled($data['destination'] ?? null) ? (string) $data['destination'] : null,
                        );
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();

                        return;
                    } catch (ModelNotFoundException) {
                        Notification::make()->title('The saved report is unavailable.')->danger()->send();

                        return;
                    }

                    Notification::make()->title('Report scheduled')->success()->send();
                }),
        ];
    }

    private function reportPicker(mixed $reportId): Select
    {
        $options = app(ReportConfiguration::class)->savedReportOptions(requireProperty: true);

        return Select::make('report_id')->label('Saved report')
            ->helperText('Only active reports saved for one property appear here. Edit the saved report to assign a property.')
            ->options($options)
            ->default(is_string($reportId) && isset($options[$reportId]) ? $reportId : null)
            ->searchable()->required();
    }

    /** @return array<string, string> */
    private function channelOptions(): array
    {
        $requester = ReportOperationsAccess::requester();

        if ($requester === null) {
            return [];
        }

        $configured = config('signals.reporting.notifications.destinations', []);
        $configured = is_array($configured) ? $configured : [];

        return array_filter(['email' => 'Email', 'slack' => 'Slack', 'webhook' => 'Webhook'], static function (string $channel) use ($requester, $configured): bool {
            $permission = SignalPermission::forChannel($channel);

            return $permission !== null
                && FilamentGate::allowsFor($requester, $permission)
                && is_array($configured[$channel] ?? null)
                && $configured[$channel] !== [];
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<array<string, mixed>> */
    public function getExports(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(ReportExportRead::class)->recent(ReportOperationsAccess::authorize());
    }

    /** @return list<array<string, mixed>> */
    public function getSchedules(): array
    {
        if (! $this->canSchedule()) {
            return [];
        }

        return app(ReportScheduleRead::class)->recent(ReportOperationsAccess::authorize(schedule: true));
    }

    /** @return array<string, string> */
    public function getPropertyOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(TelemetryRead::class)->propertyOptions();
    }

    /** @return array<string, string> */
    public function getReportOptions(): array
    {
        abort_unless($this->canSchedule(), 403);

        return app(ReportConfiguration::class)->savedReportOptions(requireProperty: true);
    }

    public function downloadExport(string $id): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        $result = app(ReportExportRead::class)->download($id, ReportOperationsAccess::authorize());

        return response()->streamDownload($result['stream'], 'signals-export.' . $result['format'], ['Cache-Control' => 'private, no-store', 'Content-Type' => $result['format'] === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function removeSchedule(string $id): void
    {
        abort_unless($this->canSchedule(), 403);
        abort_unless(Str::isUuid($id), 404);
        app(ReportScheduleAdministration::class)->delete(ReportOperationsAccess::authorize(schedule: true), $id);

        Notification::make()->title('Schedule removed')->success()->send();
    }
}
