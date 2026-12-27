<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use AIArmada\FilamentSignals\Platform\SignalsUiConfig;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

final class EventTrendWidget extends ChartWidget
{
    use InteractsWithPageFilters;

    public static function canView(): bool
    {
        return FilamentGate::allows(SignalPermission::ReportView);
    }

    protected ?string $heading = 'Events and outcomes by day';

    protected int | string | array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    protected function getData(): array
    {
        $scope = DashboardScope::fromFilters($this->pageFilters);
        $read = app(DashboardRead::class);
        $trend = $read->trend($scope->property, $scope->from, $scope->to);

        $data = [
            'datasets' => [
                [
                    'label' => 'Events',
                    'data' => array_map(static fn (array $row): int => $row['events'], $trend),
                    'borderColor' => 'rgb(14, 116, 144)',
                    'backgroundColor' => 'rgba(14, 116, 144, 0.15)',
                    'fill' => true,
                    'tension' => 0.3,
                ],
                [
                    'label' => SignalsUiConfig::outcomesLabel(),
                    'data' => array_map(static fn (array $row): int => $row['conversions'], $trend),
                    'borderColor' => 'rgb(22, 163, 74)',
                    'backgroundColor' => 'rgba(22, 163, 74, 0.12)',
                    'fill' => false,
                    'tension' => 0.3,
                ],
            ],
            'labels' => array_map(static fn (array $row): string => $row['date'], $trend),
        ];

        if ($scope->compare) {
            $previousScope = $scope->previous();
            $previous = $read->trend($previousScope->property, $previousScope->from, $previousScope->to);
            $currentByDay = array_column($trend, null, 'date');
            $previousByDay = array_column($previous, null, 'date');
            $dates = [];
            $events = [];
            $outcomes = [];
            $previousEvents = [];
            $previousOutcomes = [];

            for ($day = $scope->from, $prior = $previousScope->from; $day <= $scope->to; $day = $day->addDay(), $prior = $prior->addDay()) {
                $date = $day->toDateString();
                $priorDate = $prior->toDateString();
                $dates[] = $date;
                $events[] = $currentByDay[$date]['events'] ?? null;
                $outcomes[] = $currentByDay[$date]['conversions'] ?? null;
                $previousEvents[] = $previousByDay[$priorDate]['events'] ?? null;
                $previousOutcomes[] = $previousByDay[$priorDate]['conversions'] ?? null;
            }

            $data['labels'] = $dates;
            $data['datasets'][0]['data'] = $events;
            $data['datasets'][1]['data'] = $outcomes;
            $data['datasets'][] = ['label' => 'Events (previous period)', 'data' => $previousEvents, 'borderColor' => 'rgb(14, 116, 144)', 'borderDash' => [5, 5], 'fill' => false];
            $data['datasets'][] = ['label' => SignalsUiConfig::outcomesLabel() . ' (previous period)', 'data' => $previousOutcomes, 'borderColor' => 'rgb(22, 163, 74)', 'borderDash' => [5, 5], 'fill' => false];
        }

        return $data;
    }

    protected function getType(): string
    {
        return 'line';
    }
}
