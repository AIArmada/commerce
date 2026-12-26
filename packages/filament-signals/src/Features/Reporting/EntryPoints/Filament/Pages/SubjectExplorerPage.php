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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

abstract class SubjectExplorerPage extends Page
{
    use InteractsWithSignalsDateRange {
        updatedTrackedPropertyId as protected sanitizeTrackedPropertyFilter;
        updatedSignalSegmentId as protected sanitizeSegmentFilter;
        updatedDateFrom as protected sanitizeDateFromFilter;
        updatedDateTo as protected sanitizeDateToFilter;
    }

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
        $this->sanitizeVisitorId();
    }

    public function updatedTrackedPropertyId(): void
    {
        $this->sanitizeTrackedPropertyFilter();
        $this->resetExplorerScope();
    }

    public function updatedSignalSegmentId(): void
    {
        $this->sanitizeSegmentFilter();
        $this->resetExplorerScope();
    }

    public function updatedDateFrom(): void
    {
        $this->sanitizeDateFromFilter();
        $this->resetExplorerScope();
    }

    public function updatedDateTo(): void
    {
        $this->sanitizeDateToFilter();
        $this->resetExplorerScope();
    }

    public function updatedVisitorId(): void
    {
        $this->sanitizeVisitorId();
        $this->resetExplorerScope();
    }

    private function sanitizeVisitorId(): void
    {
        if ($this->visitorId !== '' && ! Str::isUuid($this->visitorId)) {
            $this->visitorId = '';
        }
    }

    private function resetExplorerScope(): void
    {
        $this->listCursor = null;
        $this->cursorScope = '';
        $this->timelineCursor = null;
        $this->selectedActor = '';
        $this->selectedScope = '';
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

        $visitorId = static::kind() === 'session' && $this->visitorId !== '' && Str::isUuid($this->visitorId)
            ? $this->visitorId
            : null;

        try {
            return app(SubjectExplorerRead::class)->page(
                $this->scope(),
                static::kind(),
                $visitorId,
                $this->cursorScope === $this->scopeKey() ? $this->listCursor : null,
            );
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
            return ['rows' => [], 'next' => null];
        }
    }

    /** @return array{rows: list<array<string, mixed>>, next: string|null} */
    public function getTimeline(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->selectedActor === '' || $this->selectedScope !== $this->scopeKey()) {
            return ['rows' => [], 'next' => null];
        }

        try {
            return app(SubjectExplorerRead::class)->timeline($this->scope(), static::kind(), $this->selectedActor, $this->timelineCursor);
        } catch (InvalidArgumentException | ModelNotFoundException | AuthorizationException) {
            return ['rows' => [], 'next' => null];
        }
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
        $this->cursorScope = '';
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
