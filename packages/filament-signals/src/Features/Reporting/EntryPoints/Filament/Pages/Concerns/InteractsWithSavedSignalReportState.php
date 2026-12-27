<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns;

use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

trait InteractsWithSavedSignalReportState
{
    abstract public static function savedReportType(): string;

    protected function initializeSavedReportState(): void
    {
        $this->applySavedReportState(overwrite: false);
    }

    protected function savedReportHeaderAction(): Action
    {
        $options = app(ReportConfiguration::class)->savedReportOptions(static::savedReportType());

        return Action::make('savedReport')
            ->label(fn (): string => $options[$this->savedReportId] ?? (static::savedReportType() === 'conversion_funnel' ? 'Choose funnel' : 'Open report'))
            ->outlined()
            ->icon(Heroicon::OutlinedBookmarkSquare)
            ->schema([
                Select::make('savedReportId')
                    ->label('Saved Report')
                    ->options($options)
                    ->searchable()
                    ->required()
                    ->preload(),
            ])
            ->fillForm(fn (): array => ['savedReportId' => $this->savedReportId])
            ->action(function (array $data): void {
                $this->savedReportId = is_string($data['savedReportId'] ?? null) ? $data['savedReportId'] : '';
                $this->updatedSavedReportId();
            });
    }

    public function updatedSavedReportId(): void
    {
        $this->applySavedReportState(overwrite: true);
        $this->initializeDefaultDateRange();

        if (method_exists($this, 'resetTable')) {
            $this->resetTable();
        }
    }

    private function applySavedReportState(bool $overwrite): void
    {
        $this->savedReportId = app(SignalsReportStateSanitizer::class)
            ->sanitizeSavedReportId($this->savedReportId, static::savedReportType());

        $savedReport = app(ReportConfiguration::class)->savedReport(static::savedReportType(), $this->savedReportId);

        if ($savedReport === null) {
            return;
        }

        if ($overwrite || $this->trackedPropertyId === '') {
            $this->trackedPropertyId = $savedReport->trackedPropertyId ?? '';
        }

        if ($overwrite || $this->signalSegmentId === '') {
            $this->signalSegmentId = $savedReport->segmentId ?? '';
        }

        $metric = $savedReport->settings['metric'] ?? null;
        $days = static::savedReportType() === 'event_explorer' && is_string($metric)
            ? AnalyticsQuery::requiredCalendarDays($metric)
            : null;

        if ($days !== null && ! isset($savedReport->filters['date_from'], $savedReport->filters['date_to'])
            && ($overwrite || ($this->dateFrom === '' && $this->dateTo === ''))) {
            $this->applyQuickRange($days);
        }

        if ($overwrite || $this->dateFrom === '') {
            $this->dateFrom = $savedReport->filters['date_from'] ?? $this->dateFrom;
        }

        if ($overwrite || $this->dateTo === '') {
            $this->dateTo = $savedReport->filters['date_to'] ?? $this->dateTo;
        }
    }
}
