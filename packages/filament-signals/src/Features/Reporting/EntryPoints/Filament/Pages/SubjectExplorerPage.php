<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns\InteractsWithSignalsDateRange;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\SubjectExplorerRead;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use Filament\Pages\Page;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

abstract class SubjectExplorerPage extends Page
{
    use InteractsWithSignalsDateRange;

    protected static ?string $navigationParentItem = SignalsNavigation::AUDIENCE;

    protected string $view = 'filament-signals::pages.subject-explorer';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    #[Url]
    public string $trackedPropertyId = '';

    #[Url]
    public string $signalSegmentId = '';

    #[Url]
    public string $visitorId = '';

    #[Locked]
    public string $selectedActor = '';

    #[Locked]
    public string $selectedScope = '';

    #[Locked]
    public string $cursorScope = '';

    #[Locked]
    public ?string $listCursor = null;

    #[Locked]
    public ?string $timelineCursor = null;

    abstract public static function kind(): string;

    public function mount(): void
    {
        $this->initializeDefaultDateRange();
    }

    public static function canAccess(): bool
    {
        return (bool) config('filament-signals.features.' . static::kind() . '_explorer', false)
            && FilamentGate::allows(SignalPermission::ReportView)
            && FilamentGate::allows(SignalPermission::SubjectView);
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.' . static::kind() . '_explorer', 25);
    }

    protected function getHeaderActions(): array
    {
        return $this->getDateRangeHeaderActions(app(TelemetryRead::class)->propertyOptions(), app(SegmentOptions::class)->getSegmentOptions());
    }

    /** @return array{rows: list<array<string, mixed>>, next: string|null} */
    public function getList(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->trackedPropertyId === '') {
            return ['rows' => [], 'next' => null];
        }

        return app(SubjectExplorerRead::class)->page(
            $this->scope(),
            static::kind(),
            static::kind() === 'session' && $this->visitorId !== '' ? $this->visitorId : null,
            $this->cursorScope === $this->scopeKey() ? $this->listCursor : null,
        );
    }

    /** @return array{rows: list<array<string, mixed>>, next: string|null} */
    public function getTimeline(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->selectedActor === '' || $this->selectedScope !== $this->scopeKey()) {
            return ['rows' => [], 'next' => null];
        }

        return app(SubjectExplorerRead::class)->timeline($this->scope(), static::kind(), $this->selectedActor, $this->timelineCursor);
    }

    public function openTimeline(string $id): void
    {
        abort_unless(static::canAccess() && Str::isUuid($id), 403);
        $this->selectedActor = $id;
        $this->selectedScope = $this->scopeKey();
        $this->timelineCursor = null;
    }

    public function nextList(): void
    {
        $next = $this->getList()['next'];

        if ($next !== null) {
            $this->cursorScope = $this->scopeKey();
            $this->listCursor = $next;
        }
    }

    public function firstList(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->listCursor = null;
    }

    public function nextTimeline(): void
    {
        $next = $this->getTimeline()['next'];

        if ($next !== null) {
            $this->timelineCursor = $next;
        }
    }

    public function firstTimeline(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->timelineCursor = null;
    }

    public function sessionUrl(string $id): string
    {
        abort_unless(static::canAccess() && SessionExplorer::canAccess() && Str::isUuid($id), 403);

        return SessionExplorer::getUrl(['trackedPropertyId' => $this->trackedPropertyId, 'visitorId' => $id, 'dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo, 'signalSegmentId' => $this->signalSegmentId]);
    }

    private function scope(): AnalyticsQuery
    {
        return new AnalyticsQuery($this->dateFrom, $this->dateTo, propertyId: $this->trackedPropertyId, segmentId: $this->signalSegmentId !== '' ? $this->signalSegmentId : null);
    }

    private function scopeKey(): string
    {
        return hash('sha256', json_encode([$this->trackedPropertyId, $this->dateFrom, $this->dateTo, $this->signalSegmentId, $this->visitorId], JSON_THROW_ON_ERROR));
    }
}
