<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns;

use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsDateRangePreset;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Throwable;

trait InteractsWithSignalsDateRange
{
    protected function refreshSignalsTable(): void
    {
        if (method_exists($this, 'resetTable')) {
            $this->resetTable();
        }
    }

    protected function initializeDefaultDateRange(): void
    {
        if ($this->dateFrom === '') {
            $this->dateFrom = CarbonImmutable::now()->subDays(29)->toDateString();
        }

        if ($this->dateTo === '') {
            $this->dateTo = CarbonImmutable::now()->toDateString();
        }

        $this->sanitizeSignalsFilterState();
    }

    /**
     * @param  array<string, string>  $trackedPropertyOptions
     * @param  array<string, string>  $signalSegmentOptions
     * @return array<int, Action|ActionGroup>
     */
    protected function getDateRangeHeaderActions(array $trackedPropertyOptions = [], array $signalSegmentOptions = []): array
    {
        return [
            Action::make('filters')
                ->label('Filters')
                ->icon(Heroicon::OutlinedCalendar)
                ->form([
                    DatePicker::make('from')
                        ->label('From')
                        ->default($this->dateFrom)
                        ->required(),
                    DatePicker::make('to')
                        ->label('To')
                        ->default($this->dateTo)
                        ->required(),
                    Select::make('tracked_property_id')
                        ->label('Property')
                        ->options($trackedPropertyOptions)
                        ->default($this->trackedPropertyId !== '' ? $this->trackedPropertyId : null)
                        ->searchable(),
                    Select::make('signal_segment_id')
                        ->label('Segment')
                        ->options($signalSegmentOptions)
                        ->default($this->signalSegmentId !== '' ? $this->signalSegmentId : null)
                        ->searchable(),
                ])
                ->action(function (array $data): void {
                    try {
                        $from = CarbonImmutable::parse((string) $data['from'])->toDateString();
                        $to = CarbonImmutable::parse((string) $data['to'])->toDateString();
                    } catch (Throwable) {
                        $this->sanitizeSignalsFilterState();

                        return;
                    }

                    $this->dateFrom = $from;
                    $this->dateTo = $to;
                    $this->trackedPropertyId = is_string($data['tracked_property_id'] ?? null)
                        ? $data['tracked_property_id']
                        : '';
                    $this->signalSegmentId = is_string($data['signal_segment_id'] ?? null)
                        ? $data['signal_segment_id']
                        : '';

                    $this->sanitizeSignalsFilterState();
                    $this->refreshSignalsTable();
                }),
            SignalsDateRangePreset::actionGroup(
                fn (SignalsDateRangePreset $preset): bool => $this->applyDatePreset($preset),
            ),
        ];
    }

    protected function applyDatePreset(SignalsDateRangePreset $preset): bool
    {
        $range = $preset->resolve();
        $this->dateFrom = $range['from'];
        $this->dateTo = $range['to'];
        $this->sanitizeSignalsFilterState();
        $this->refreshSignalsTable();

        return true;
    }

    protected function applyQuickRange(int $days): bool
    {
        $this->dateFrom = CarbonImmutable::now()->subDays($days - 1)->toDateString();
        $this->dateTo = CarbonImmutable::now()->toDateString();

        return true;
    }

    protected function sanitizeSignalsFilterState(): void
    {
        $sanitizer = app(SignalsReportStateSanitizer::class);

        $range = $sanitizer->sanitizeDateRange($this->dateFrom, $this->dateTo);
        $this->dateFrom = $range['from'];
        $this->dateTo = $range['to'];
        $this->trackedPropertyId = $sanitizer->sanitizeTrackedPropertyId($this->trackedPropertyId);
        $this->signalSegmentId = $sanitizer->sanitizeSignalSegmentId($this->signalSegmentId);
    }

    public function updatedTrackedPropertyId(): void
    {
        $this->trackedPropertyId = app(SignalsReportStateSanitizer::class)
            ->sanitizeTrackedPropertyId($this->trackedPropertyId);
        $this->refreshSignalsTable();
    }

    public function updatedSignalSegmentId(): void
    {
        $this->signalSegmentId = app(SignalsReportStateSanitizer::class)
            ->sanitizeSignalSegmentId($this->signalSegmentId);
        $this->refreshSignalsTable();
    }

    public function updatedDateFrom(): void
    {
        $this->sanitizeSignalsFilterState();
        $this->refreshSignalsTable();
    }

    public function updatedDateTo(): void
    {
        $this->sanitizeSignalsFilterState();
        $this->refreshSignalsTable();
    }
}
