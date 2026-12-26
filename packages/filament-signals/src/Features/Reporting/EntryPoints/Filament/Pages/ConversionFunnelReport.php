<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\ConversionFunnelReportRead;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class ConversionFunnelReport extends ReportPage
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static ?string $navigationLabel = 'Conversion Funnel';

    protected static ?string $navigationParentItem = SignalsNavigation::CONVERSION;

    protected static ?string $title = 'Conversion Funnel';

    protected static ?string $slug = 'signals/conversion-funnel';

    protected string $view = 'filament-signals::pages.conversion-funnel-report';

    /**
     * @var array{summary: array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}, stages: list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>}|null
     */
    private ?array $reportCache = null;

    /** @var list<string|null> */
    private array $reportCacheParameters = [];

    /**
     * @return array{summary: array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}, stages: list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>}
     */
    private function report(): array
    {
        $parameters = [
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
            $this->savedReportId !== '' ? $this->savedReportId : null,
        ];

        if ($this->reportCache === null || $this->reportCacheParameters !== $parameters) {
            $this->reportCache = app(ConversionFunnelReportRead::class)->report(...$parameters);
            $this->reportCacheParameters = $parameters;
        }

        return $this->reportCache;
    }

    public static function savedReportType(): string
    {
        return 'conversion_funnel';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.conversion_funnel', 16);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.conversion_funnel', true)
            && static::canAccess();
    }

    /**
     * @return array{started:int,completed:int,paid:int,started_label:string,completed_label:string,paid_label:string,start_to_complete_rate:float,complete_to_paid_rate:float,overall_rate:float,start_drop_off:int,complete_drop_off:int,revenue_minor?:int,currency?:string,revenue?:array<string, int>}
     */
    public function getSummary(): array
    {
        return $this->report()['summary'];
    }

    /**
     * @return list<array{label:string,event_name:string,count:int,optional:bool,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,breakdown_dimension:string,breakdown:list<array{value:string|null,count:int,matched_count:int,average_duration_seconds:float|null,rate_from_previous:float,rate_from_start:float,drop_off:int,revenue:array<string, int>}>,revenue_minor?:int,currency?:string,revenue?:array<string, int>}>
     */
    public function getStages(): array
    {
        return $this->report()['stages'];
    }
}
