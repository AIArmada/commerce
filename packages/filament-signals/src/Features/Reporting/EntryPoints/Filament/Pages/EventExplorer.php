<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

final class EventExplorer extends ReportPage
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Event Explorer';

    protected static ?string $title = 'Event Explorer';

    protected static ?string $slug = 'signals/event-explorer';

    protected string $view = 'filament-signals::pages.event-explorer';

    /** @var array<string, mixed> */
    public array $explorerSettings = [];

    protected function savedReportType(): string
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
            Action::make('configureQuery')
                ->label('Configure query')
                ->schema(ExplorerFields::schema())
                ->fillForm($this->settings())
                ->action(function (array $data): void {
                    $this->savedReportId = '';
                    $this->explorerSettings = $data;
                }),
        ];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return app(ReportConfiguration::class)->savedReport($this->savedReportType(), $this->savedReportId)?->settings ?? $this->explorerSettings;
    }

    /** @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null, error?: string} */
    public function getResult(): array
    {
        abort_unless(static::canAccess(), 403);

        try {
            $query = AnalyticsQuery::fromSettings($this->dateFrom, $this->dateTo, $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $this->settings());

            if (! config('signals.features.monetary.enabled', true) && in_array($query->field, ['revenue_minor', 'refunded_minor', 'net_revenue_minor'], true)) {
                throw new InvalidArgumentException('Monetary reporting is disabled.');
            }

            return app(AnalyticsRead::class)->query($query);
        } catch (InvalidArgumentException $exception) {
            return ['rows' => [], 'truncated' => false, 'currency' => null, 'error' => $exception->getMessage()];
        }
    }
}
