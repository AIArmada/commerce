<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Features\Ingestion\Api\DevicesReportRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;

final class DevicesReport extends ReportPage implements HasTable
{
    use InteractsWithTable;

    /** @var 'device_type'|'browser'|'os'|'brand_model' */
    #[Url]
    public string $activeTab = 'device_type';

    #[Url]
    public bool $includeBots = false;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static ?string $navigationLabel = 'Devices & Technology';

    protected static ?string $navigationParentItem = SignalsNavigation::AUDIENCE;

    protected static ?string $title = 'Devices & Technology';

    protected static ?string $slug = 'signals/devices';

    protected string $view = 'filament-signals::pages.devices-report';

    public static function savedReportType(): string
    {
        return 'devices';
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.devices_report', 23);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('filament-signals.features.devices_report', true)
            && static::canAccess();
    }

    /**
     * @return array{sessions:int,browsers:int,operating_systems:int,brands:int,bots:int}
     */
    public function getSummary(): array
    {
        return app(DevicesReportRead::class)->summary(
            $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId !== '' ? $this->signalSegmentId : null,
        );
    }

    public function setTab(string $tab): void
    {
        abort_unless(static::canAccess(), 403);
        abort_unless(in_array($tab, ['brand_model', 'browser', 'device_type', 'os'], true), 422);

        $this->activeTab = $tab;
        $this->resetTable();
    }

    public function toggleBots(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->includeBots = ! $this->includeBots;
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        $propertyId = $this->trackedPropertyId !== '' ? $this->trackedPropertyId : null;
        $excludeBots = ! $this->includeBots;

        $query = match ($this->activeTab) {
            'browser' => SignalSession::browserRows($propertyId, $this->dateFrom, $this->dateTo, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $excludeBots),
            'os' => SignalSession::operatingSystemRows($propertyId, $this->dateFrom, $this->dateTo, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $excludeBots),
            'brand_model' => SignalSession::brandModelRows($propertyId, $this->dateFrom, $this->dateTo, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $excludeBots),
            default => SignalSession::deviceTypeRows($propertyId, $this->dateFrom, $this->dateTo, $this->signalSegmentId !== '' ? $this->signalSegmentId : null, $excludeBots),
        };

        $columns = match ($this->activeTab) {
            'browser' => [
                TextColumn::make('browser')
                    ->label('Browser')
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('sessions')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
            ],
            'os' => [
                TextColumn::make('os')
                    ->label('Operating System')
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('sessions')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
            ],
            'brand_model' => [
                TextColumn::make('device_brand')
                    ->label('Brand')
                    ->weight('medium')
                    ->searchable(),
                TextColumn::make('sessions')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
            ],
            default => [
                TextColumn::make('device_type')
                    ->label('Device Type')
                    ->weight('medium')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst((string) ($state ?? 'unknown'))),
                TextColumn::make('sessions')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
                TextColumn::make('visitors')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),
            ],
        };

        return $table
            ->query($query)
            ->defaultSort('sessions', 'desc')
            ->defaultKeySort(false)
            ->columns($columns)
            ->emptyStateHeading(fn (): string => filled($this->tableSearch) ? 'No devices match this search' : 'No device data recorded yet')
            ->emptyStateDescription(fn (): string => filled($this->tableSearch)
                ? 'Try a different browser, operating system, or device value.'
                : 'Device information will appear here once Signals starts capturing traffic with User-Agent parsing enabled.');
    }
}
