<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsDateRangePreset;
use AIArmada\FilamentSignals\Features\Reporting\Support\SignalsReportStateSanitizer;
use AIArmada\FilamentSignals\Platform\SignalsNavigation;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapPageOption;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResult;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapType;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotAdministration;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use AIArmada\Signals\Features\Reporting\Api\SegmentOptions;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\URL as UrlFacade;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use RuntimeException;
use Throwable;

final class Heatmaps extends Page
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedFire;

    protected static ?string $navigationLabel = 'Heatmaps';

    protected static ?string $navigationParentItem = SignalsNavigation::BEHAVIOR;

    protected static ?string $title = 'Visual Heatmaps';

    protected static ?string $slug = 'signals/heatmaps';

    protected string $view = 'filament-signals::pages.heatmaps';

    #[Url]
    public string $trackedPropertyId = '';

    #[Url]
    public string $path = '';

    #[Url]
    public string $pageVersion = '';

    #[Url]
    public string $viewport = 'desktop';

    #[Url]
    public string $dateFrom = '';

    #[Url]
    public string $dateTo = '';

    #[Url]
    public string $signalSegmentId = '';

    #[Url]
    public string $mapType = 'click';

    #[Url]
    public int $opacity = 70;

    #[Url]
    public int $elementPage = 1;

    /** @var array{result: HeatmapResult|null, error: string|null}|null */
    private ?array $cachedState = null;

    private string $cachedStateKey = '';

    /** @var list<HeatmapPageOption>|null */
    private ?array $cachedPageOptions = null;

    public static function canAccess(): bool
    {
        return (bool) config('filament-signals.features.heatmaps', true) && FilamentGate::allows(SignalPermission::ReportView);
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-signals.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return (int) config('filament-signals.resources.navigation_sort.heatmaps', 25);
    }

    public function mount(): void
    {
        $this->sanitizeState();
        $this->selectDefaultPage();
    }

    public function updatedTrackedPropertyId(): void
    {
        $this->path = '';
        $this->pageVersion = '';
        $this->elementPage = 1;
        $this->cachedPageOptions = null;
        $this->forgetState();
        $this->sanitizeState();
        $this->selectDefaultPage();
    }

    public function updatedPath(): void
    {
        $this->pageVersion = '';
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
        $this->selectDefaultPage();
    }

    public function updatedPageVersion(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedViewport(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedMapType(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedDateFrom(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedDateTo(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedSignalSegmentId(): void
    {
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedOpacity(): void
    {
        $this->forgetState();
        $this->sanitizeState();
    }

    public function updatedElementPage(): void
    {
        $this->forgetState();
        $this->sanitizeState();
    }

    public function previousElementPage(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->sanitizeState();
        $state = $this->heatmapState();
        $result = $state['result'];
        $this->elementPage = max(1, min($result instanceof HeatmapResult ? max(1, (int) ceil($result->elementTotal / max(1, $result->elementLimit))) : 1, $this->elementPage - 1));
        $this->forgetState();
    }

    public function nextElementPage(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->sanitizeState();
        $state = $this->heatmapState();
        $result = $state['result'];
        $maximum = $result instanceof HeatmapResult ? max(1, (int) ceil($result->elementTotal / max(1, $result->elementLimit))) : 1;
        $this->elementPage = min($maximum, $this->elementPage + 1);
        $this->forgetState();
    }

    /** @return array<string, string> */
    public function getPropertyOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(TelemetryRead::class)->propertyOptions();
    }

    /** @return list<HeatmapPageOption> */
    public function getPageOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->cachedPageOptions !== null) {
            return $this->cachedPageOptions;
        }

        if ($this->trackedPropertyId === '') {
            return $this->cachedPageOptions = [];
        }

        try {
            return $this->cachedPageOptions = app(HeatmapRead::class)->pages($this->trackedPropertyId);
        } catch (Throwable) {
            return $this->cachedPageOptions = [];
        }
    }

    /** @return array<string, string> */
    public function getPathOptions(): array
    {
        $options = [];

        foreach ($this->getPageOptions() as $option) {
            $options[$option->path] = $option->path;
        }

        return $options;
    }

    /** @return array<string, string> */
    public function getPageVersionOptions(): array
    {
        $options = [];

        foreach ($this->getPageOptions() as $option) {
            if ($this->path !== '' && $option->path !== $this->path) {
                continue;
            }

            $options[$option->pageVersion] = $option->pageVersion;
        }

        return $options;
    }

    /** @return array<string, string> */
    public function getSegmentOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        return app(SegmentOptions::class)->getSegmentOptions();
    }

    /** @return array<string, string> */
    public function getViewportOptions(): array
    {
        $options = [];

        foreach (HeatmapViewport::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /** @return array<string, string> */
    public function getMapTypeOptions(): array
    {
        return [
            HeatmapType::Click->value => 'Clicks',
            HeatmapType::Rage->value => 'Rage clicks',
            HeatmapType::Dead->value => 'Dead clicks',
            HeatmapType::Scroll->value => 'Scroll reach',
            HeatmapType::Element->value => 'Elements',
        ];
    }

    /**
     * @return array{result: HeatmapResult|null, error: string|null}
     */
    public function heatmapState(): array
    {
        abort_unless(static::canAccess(), 403);

        if ($this->trackedPropertyId === '' || $this->path === '' || $this->pageVersion === '') {
            return ['result' => null, 'error' => null];
        }

        $viewport = HeatmapViewport::tryFrom($this->viewport);
        $type = HeatmapType::tryFrom($this->mapType);

        if (! $viewport instanceof HeatmapViewport || ! $type instanceof HeatmapType) {
            return ['result' => null, 'error' => 'Select a supported viewport and map type.'];
        }

        $key = $this->stateKey();

        if ($this->cachedState !== null && $this->cachedStateKey === $key) {
            return $this->cachedState;
        }

        $result = null;
        $error = null;

        try {
            $query = new HeatmapQuery(
                from: $this->dateFrom,
                until: $this->dateTo,
                propertyId: $this->trackedPropertyId,
                path: $this->path,
                pageVersion: $this->pageVersion,
                viewport: $viewport,
                type: $type,
                segmentId: $this->signalSegmentId === '' ? null : $this->signalSegmentId,
                elementPage: $this->elementPage,
                elementLimit: HeatmapQuery::DEFAULT_ELEMENT_LIMIT,
            );
            $result = app(HeatmapRead::class)->query($query);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (ModelNotFoundException | AuthorizationException | RuntimeException) {
            $error = 'Heatmap data is unavailable.';
        }

        $this->cachedStateKey = $key;

        return $this->cachedState = ['result' => $result, 'error' => $error];
    }

    public function canCaptureSnapshots(): bool
    {
        return static::canAccess() && FilamentGate::allows(SignalPermission::HeatmapCapture);
    }

    public function getSnapshotUrl(?PageSnapshotDescriptor $snapshot): ?string
    {
        abort_unless(static::canAccess(), 403);

        if (! $snapshot instanceof PageSnapshotDescriptor || ! $snapshot->isReady() || $this->trackedPropertyId === '') {
            return null;
        }

        $verified = app(PageSnapshotRead::class)->find($snapshot->id);

        if (! $verified instanceof PageSnapshotDescriptor || ! $verified->isReady() || $verified->propertyId !== $this->trackedPropertyId) {
            return null;
        }

        $panel = Filament::getCurrentOrDefaultPanel();

        if (! $panel instanceof Panel) {
            return null;
        }

        $parameters = ['snapshot' => $verified->id, 'property' => $verified->propertyId];

        if ($panel->hasTenancy()) {
            $tenant = Filament::getTenant();

            if (! $tenant instanceof Model) {
                return null;
            }

            $parameters = ['tenant' => $tenant, ...$parameters];
        }

        return UrlFacade::temporarySignedRoute(
            $panel->generateRouteName('filament-signals.heatmap-snapshot'),
            CarbonImmutable::now()->addMinutes(5),
            $parameters,
        );
    }

    public function requestCapture(): void
    {
        $this->prepareCapture(false);
    }

    public function refreshCapture(): void
    {
        $this->prepareCapture(true);
    }

    public function retryFailedSnapshot(): void
    {
        abort_unless(static::canAccess() && FilamentGate::allows(SignalPermission::HeatmapCapture), 403);
        $this->sanitizeState();
        $state = $this->heatmapState();
        $snapshot = $state['result']?->snapshot;

        if (! $snapshot instanceof PageSnapshotDescriptor || $snapshot->status !== PageSnapshotStatus::Failed) {
            return;
        }

        $verified = app(PageSnapshotRead::class)->find($snapshot->id);

        if (! $verified instanceof PageSnapshotDescriptor || $verified->status !== PageSnapshotStatus::Failed || $verified->propertyId !== $this->trackedPropertyId) {
            $this->forgetState();
            Notification::make()->title('Page snapshot is no longer available for retry.')->danger()->send();

            return;
        }

        try {
            app(PageSnapshotAdministration::class)->retry($verified->id);
            Notification::make()->title('Page snapshot capture requeued.')->success()->send();
        } catch (InvalidArgumentException | AuthorizationException | RuntimeException) {
            Notification::make()->title('Page snapshot retry is unavailable.')->danger()->send();
        } finally {
            $this->forgetState();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            SignalsDateRangePreset::actionGroup(
                fn (SignalsDateRangePreset $preset): bool => $this->applyDatePreset($preset),
                HeatmapQuery::MAX_RANGE_DAYS,
            ),
            Action::make('captureSnapshot')
                ->label('Capture snapshot')
                ->visible(fn (): bool => static::canAccess() && FilamentGate::allows(SignalPermission::HeatmapCapture))
                ->action(fn () => $this->requestCapture()),
            Action::make('refreshSnapshot')
                ->label('Refresh snapshot')
                ->visible(fn (): bool => static::canAccess() && FilamentGate::allows(SignalPermission::HeatmapCapture))
                ->requiresConfirmation()
                ->action(fn () => $this->refreshCapture()),
        ];
    }

    private function prepareCapture(bool $force): void
    {
        abort_unless(static::canAccess() && FilamentGate::allows(SignalPermission::HeatmapCapture), 403);
        $this->forgetState();
        $this->sanitizeState();

        $viewport = HeatmapViewport::from($this->viewport);

        if ($this->trackedPropertyId === '' || $this->path === '' || $this->pageVersion === '') {
            Notification::make()->title('Choose an approved page before capturing a snapshot.')->warning()->send();

            return;
        }

        try {
            $path = app(HeatmapPagePolicy::class)->normalizePath($this->path);
            $descriptor = app(PageSnapshotAdministration::class)->request($this->trackedPropertyId, $path, $this->pageVersion, $viewport, $force);
        } catch (InvalidArgumentException | AuthorizationException | RuntimeException) {
            Notification::make()->title('Page snapshot capture is unavailable.')->danger()->send();

            return;
        }

        if ($force) {
            $queued = in_array($descriptor->status, [PageSnapshotStatus::Pending, PageSnapshotStatus::Capturing], true);

            Notification::make()
                ->title($queued ? 'Page snapshot refresh queued.' : 'Page snapshot refresh was not queued.')
                ->{$queued ? 'success' : 'warning'}()
                ->send();

            return;
        }

        match ($descriptor->status) {
            PageSnapshotStatus::Ready => Notification::make()
                ->title('Page snapshot is already up to date.')
                ->body('Use Refresh snapshot to force a new capture.')
                ->info()
                ->send(),
            PageSnapshotStatus::Failed => Notification::make()
                ->title('Page snapshot capture previously failed.')
                ->body('Use Retry screenshot capture to requeue it.')
                ->warning()
                ->send(),
            PageSnapshotStatus::Deleting => Notification::make()
                ->title('Page snapshot is unavailable.')
                ->danger()
                ->send(),
            default => Notification::make()
                ->title('Page snapshot capture is pending.')
                ->body('Capture runs in the background. Use Refresh snapshot to force a new capture.')
                ->success()
                ->send(),
        };
    }

    private function applyDatePreset(SignalsDateRangePreset $preset): bool
    {
        abort_unless(static::canAccess(), 403);
        $range = $preset->resolve();
        $this->dateFrom = $range['from'];
        $this->dateTo = $range['to'];
        $this->elementPage = 1;
        $this->forgetState();
        $this->sanitizeState();

        return true;
    }

    private function sanitizeState(): void
    {
        $sanitizer = app(SignalsReportStateSanitizer::class);
        $range = $sanitizer->sanitizeDateRange($this->dateFrom, $this->dateTo);
        $to = CarbonImmutable::parse($range['to'], 'UTC');
        $from = CarbonImmutable::parse($range['from'], 'UTC');

        if ($from->diffInDays($to) > HeatmapQuery::MAX_RANGE_DAYS - 1) {
            $from = $to->subDays(HeatmapQuery::MAX_RANGE_DAYS - 1);
        }

        $this->dateFrom = $from->toDateString();
        $this->dateTo = $to->toDateString();
        $this->trackedPropertyId = $sanitizer->sanitizeTrackedPropertyId($this->trackedPropertyId);
        $this->signalSegmentId = $sanitizer->sanitizeSignalSegmentId($this->signalSegmentId);

        $path = mb_trim($this->path);

        if ($path === '') {
            $this->path = '';
        } else {
            try {
                $this->path = (new HeatmapPagePolicy)->normalizeQueryPath($path);
            } catch (InvalidArgumentException) {
                $this->path = '';
            }
        }

        $version = mb_trim($this->pageVersion);
        $this->pageVersion = preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $version) === 1 ? $version : '';
        $this->viewport = (HeatmapViewport::tryFrom($this->viewport) ?? HeatmapViewport::Desktop)->value;
        $this->mapType = (HeatmapType::tryFrom($this->mapType) ?? HeatmapType::Click)->value;
        $this->opacity = max(0, min(100, $this->opacity));
        $this->elementPage = max(1, $this->elementPage);
    }

    private function selectDefaultPage(): void
    {
        if ($this->trackedPropertyId === '') {
            return;
        }

        $options = $this->getPageOptions();

        if ($options === []) {
            return;
        }

        if ($this->path === '' && $this->pageVersion === '') {
            $this->path = $options[0]->path;
            $this->pageVersion = $options[0]->pageVersion;

            return;
        }

        if ($this->path !== '') {
            $versions = array_values(array_filter($options, fn (HeatmapPageOption $option): bool => $option->path === $this->path));

            if ($this->pageVersion === '' && $versions !== []) {
                $this->pageVersion = $versions[0]->pageVersion;
            }

            return;
        }

        foreach ($options as $option) {
            if ($option->pageVersion === $this->pageVersion) {
                $this->path = $option->path;

                return;
            }
        }

        $this->path = $options[0]->path;
        $this->pageVersion = $options[0]->pageVersion;
    }

    private function stateKey(): string
    {
        return serialize([
            $this->trackedPropertyId,
            $this->path,
            $this->pageVersion,
            $this->viewport,
            $this->dateFrom,
            $this->dateTo,
            $this->signalSegmentId,
            $this->mapType,
            $this->elementPage,
        ]);
    }

    private function forgetState(): void
    {
        $this->cachedState = null;
        $this->cachedStateKey = '';
    }
}
