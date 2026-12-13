<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\FormatsSignalsReportValues;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSavedSignalReportState;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSignalsDateRange;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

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

    protected function getHeaderActions(): array
    {
        return [
            ...$this->getDateRangeHeaderActions(
                app(TelemetryRead::class)->propertyOptions(),
                app(SegmentOptions::class)->getSegmentOptions(),
            ),
            $this->savedReportHeaderAction(),
        ];
    }

    public static function canAccess(): bool
    {
        return FilamentPermission::hasAbility('signal-report.view');
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }
}
