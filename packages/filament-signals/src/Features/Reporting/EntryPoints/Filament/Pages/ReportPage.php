<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\FormatsSignalsReportValues;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSavedSignalReportState;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSignalsDateRange;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Features\Reporting\Support\ReportOperationsAccess;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * @property-read array<string, string> $reportProperties
 * @property-read array<string, string> $reportSegments
 */
abstract class ReportPage extends Page
{
    use FormatsSignalsReportValues;
    use InteractsWithSavedSignalReportState;
    use InteractsWithSignalsDateRange;

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    #[Url]
    public string $trackedPropertyId = '';

    #[Url]
    public string $signalSegmentId = '';

    #[Url]
    public string $savedReportId = '';

    public function mount(): void
    {
        $this->initializeSavedReportState();
        $this->initializeDefaultDateRange();
    }

    /** @return array<string, string> */
    #[Computed]
    public function reportProperties(): array
    {
        return app(TelemetryRead::class)->propertyOptions();
    }

    /** @return array<string, string> */
    #[Computed]
    public function reportSegments(): array
    {
        return app(SegmentOptions::class)->getSegmentOptions();
    }

    public function getSubheading(): string
    {
        return implode(' · ', [
            $this->reportProperties[$this->trackedPropertyId] ?? 'All properties',
            $this->reportSegments[$this->signalSegmentId] ?? 'All visitors',
            CarbonImmutable::parse($this->dateFrom)->format('M j, Y') . ' – ' . CarbonImmutable::parse($this->dateTo)->format('M j, Y'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $actions = $this->getDateRangeHeaderActions($this->reportProperties, $this->reportSegments);

        if (config('filament-signals.features.saved_reports', true)) {
            $actions[] = $this->savedReportHeaderAction();
            if (ReportOperationsAccess::canExport()) {
                $actions[] = ActionGroup::make([
                    Action::make('exportSavedReport')->label('Export saved report')
                        ->url(fn (): string => ReportOperations::getUrl(['action' => 'exportReport', 'actionArguments' => [
                            'report' => $this->savedReportId, 'from' => $this->dateFrom, 'until' => $this->dateTo,
                        ]])),
                    Action::make('scheduleSavedReport')->label('Schedule saved report')
                        ->visible(fn (): bool => ReportOperationsAccess::canSchedule())
                        ->url(fn (): string => ReportOperations::getUrl(['action' => 'scheduleReport', 'actionArguments' => ['report' => $this->savedReportId]])),
                ])->label('Delivery')->button()->outlined()->visible(fn (): bool => $this->savedReportId !== '');
            }
            if (SavedSignalReportResource::canCreate()) {
                $actions[] = Action::make('newReport')->label($this instanceof ConversionFunnelReport ? 'New funnel' : 'New report')->icon('heroicon-m-plus')
                    ->url(fn (): string => SavedSignalReportResource::getUrl('create', [
                        'type' => static::savedReportType(),
                        'property' => $this->trackedPropertyId ?: null,
                        'segment' => $this->signalSegmentId ?: null,
                    ]));
            }
        }

        return $actions;
    }

    public static function urlForReport(SavedSignalReport $report): ?string
    {
        return $report->is_active ? self::reportUrl($report->report_type, $report->id) : null;
    }

    /** @param array<string, string> $scope */
    public static function reportUrl(string $type, string $id, array $scope = []): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        foreach (Filament::getCurrentPanel()?->getPages() ?? [] as $page) {
            if (is_subclass_of($page, self::class) && $page::savedReportType() === $type && $page::shouldRegisterNavigation()) {
                return $page::getUrl([...$scope, 'savedReportId' => $id]);
            }
        }

        return null;
    }

    public static function canAccess(): bool
    {
        return FilamentGate::allows(SignalPermission::ReportView);
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }
}
