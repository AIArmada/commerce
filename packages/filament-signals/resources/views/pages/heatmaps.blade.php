<x-filament-panels::page class="signals-report signals-heatmaps-page">
    @php($state = $this->heatmapState())
    @php($result = $state['result'])
    @php($error = $state['error'])

    <x-filament::section>
        <div class="signals-heatmap-controls">
            <label>
                <span>Property</span>
                <select wire:model.live="trackedPropertyId">
                    <option value="">Choose property</option>
                    @foreach ($this->getPropertyOptions() as $id => $name)
                        <option value="{{ $id }}" @selected($trackedPropertyId === $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Path</span>
                <select wire:model.live="path">
                    <option value="">Choose page</option>
                    @foreach ($this->getPathOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($path === $value)>{{ $label }}</option>
                    @endforeach
                    @if ($path !== '' && ! array_key_exists($path, $this->getPathOptions()))
                        <option value="{{ $path }}" selected>{{ $path }}</option>
                    @endif
                </select>
            </label>
            <label>
                <span>Layout version</span>
                <select wire:model.live="pageVersion">
                    <option value="">Choose version</option>
                    @foreach ($this->getPageVersionOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($pageVersion === $value)>{{ $label }}</option>
                    @endforeach
                    @if ($pageVersion !== '' && ! array_key_exists($pageVersion, $this->getPageVersionOptions()))
                        <option value="{{ $pageVersion }}" selected>{{ $pageVersion }}</option>
                    @endif
                </select>
            </label>
            <label>
                <span>Viewport</span>
                <select wire:model.live="viewport">
                    @foreach ($this->getViewportOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($viewport === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Map type</span>
                <select wire:model.live="mapType">
                    @foreach ($this->getMapTypeOptions() as $value => $label)
                        <option value="{{ $value }}" @selected($mapType === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>Cohort segment</span>
                <select wire:model.live="signalSegmentId">
                    <option value="">All eligible subjects</option>
                    @foreach ($this->getSegmentOptions() as $id => $name)
                        <option value="{{ $id }}" @selected($signalSegmentId === $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>From</span>
                <input type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}" max="{{ $dateTo }}">
            </label>
            <label>
                <span>To</span>
                <input type="date" wire:model.live="dateTo" value="{{ $dateTo }}" max="{{ now()->toDateString() }}">
            </label>
            <label>
                <span>Opacity</span>
                <input type="range" min="0" max="100" step="5" wire:model.live.debounce.250ms="opacity" value="{{ $opacity }}">
                <span>{{ $opacity }}%</span>
            </label>
        </div>
    </x-filament::section>

    @if ($error !== null)
        <p role="alert" class="signals-heatmap-alert">{{ $error }}</p>
    @elseif (! $result)
        <x-filament::section>
            <p class="text-sm text-gray-500">Choose a tracked property and approved page to view visual heatmaps.</p>
        </x-filament::section>
    @else
        @php($snapshotUrl = $this->getSnapshotUrl($result->snapshot))
        <x-filament::section>
            <div class="signals-heatmap-summary">
                <p class="font-medium">{{ $result->path }} · {{ $result->pageVersion }} · {{ $result->viewport->label() }} · {{ $result->from }} – {{ $result->until }}</p>
                <p class="text-sm text-gray-500">Cohort minimum: {{ $result->cohortMinimum }} distinct eligible subjects. Sampling: {{ $result->samplingPercent }}% of eligible page views. The background is one approved static layout screenshot; no session replay, DOM recording or mouse-move map is shown.</p>
                @if ($result->partialCoverage)
                    <p role="status" class="signal-heatmap-warning">Coverage is partial because earlier raw telemetry has been pruned.</p>
                @endif
                @if ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::NoData)
                    <p role="status">No eligible observations match these filters.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::Suppressed)
                    <p role="status">Results are hidden because fewer than {{ $result->cohortMinimum }} distinct eligible subjects match.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::VersionMismatch)
                    <p role="status">This layout version is not currently approved for the selected route. Historical versions are not merged or shown.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::OutsideRetention)
                    <p role="status">The selected range is outside retained raw telemetry.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::UnsupportedSegment)
                    <p role="status">The selected segment type is not supported for visual heatmaps. Choose a cohort segment.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::BackgroundPending)
                    <p role="status">The background screenshot is queued or capturing. Observations are shown without an image.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::BackgroundMissing)
                    <p role="status">No background screenshot exists for this approved page and viewport yet.</p>
                @elseif ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::BackgroundFailed)
                    <p role="status">Background screenshot capture failed for this approved page and viewport.</p>
                @endif
                @if ($result->type === \AIArmada\Signals\Features\Ingestion\Api\HeatmapType::Scroll)
                    <p class="text-sm">Observed views: {{ $result->scrollTotalViews ?? 'Not shown' }} · Distinct subjects: {{ $result->scrollTotalActors ?? 'Not shown' }}</p>
                @else
                    <p class="text-sm">Bins: {{ count($result->bins) }} · Effective resolution: {{ $result->binSize }} px · Approved elements: {{ $result->elementTotal }}</p>
                @endif
                @if ($result->snapshot instanceof \AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor)
                    <p class="text-xs text-gray-500">
                        Snapshot status: {{ $result->snapshot->status->value }} · Image: {{ $result->snapshot->imageWidth ?? '—' }}×{{ $result->snapshot->imageHeight ?? '—' }} · Captured: {{ $result->snapshot->capturedAt?->toIso8601String() ?? '—' }} · Expires: {{ $result->snapshot->expiresAt?->toIso8601String() ?? '—' }}
                        @if ($result->snapshot->failureCode) · Failure: {{ $result->snapshot->failureCode }} @endif
                    </p>
                @endif
                @if ($this->canCaptureSnapshots() && $result->snapshot?->status === \AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus::Failed)
                    <button type="button" wire:click="retryFailedSnapshot" class="signals-heatmap-action">Retry screenshot capture</button>
                @elseif ($this->canCaptureSnapshots()
                    && $snapshotUrl === null
                    && ! in_array($result->status, [
                        \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::BackgroundPending,
                        \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::VersionMismatch,
                        \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::OutsideRetention,
                        \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::UnsupportedSegment,
                    ], true))
                    <button type="button" wire:click="requestCapture" class="signals-heatmap-action">Capture approved screenshot</button>
                @endif
            </div>
        </x-filament::section>

        @if ($result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::NoData
            || $result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::Suppressed
            || $result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::VersionMismatch
            || $result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::OutsideRetention
            || $result->status === \AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus::UnsupportedSegment)
        @elseif ($result->type === \AIArmada\Signals\Features\Ingestion\Api\HeatmapType::Scroll)
            <x-filament::section heading="Scroll reach">
                @include('filament-signals::partials.heatmap-canvas', [
                    'result' => $result,
                    'snapshotUrl' => $snapshotUrl,
                    'opacity' => $opacity,
                ])
                <div class="overflow-x-auto mt-4">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                <th class="text-left">Band</th>
                                <th class="text-right">Reached views</th>
                                <th class="text-right">Reached subjects</th>
                                <th class="text-right">Reach</th>
                                <th class="text-left">Distribution</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result->bands as $band)
                                <tr wire:key="scroll-band-{{ $band->startBp }}-{{ $band->endBp }}">
                                    <td>{{ number_format($band->startBp / 100, 0) }}% – {{ number_format($band->endBp / 100, 0) }}%</td>
                                    <td class="text-right tabular-nums">{{ $band->suppressed ? 'Not shown' : $band->views }}</td>
                                    <td class="text-right tabular-nums">{{ $band->suppressed ? 'Not shown' : $band->actors }}</td>
                                    <td class="text-right tabular-nums">{{ $band->suppressed || $band->reachPercent === null ? 'Not shown' : number_format($band->reachPercent, 1) . '%' }}</td>
                                    <td>
                                        @if (! $band->suppressed && $band->reachPercent !== null)
                                            <div class="signals-heatmap-bar"><span style="width: {{ max(0, min(100, $band->reachPercent)) }}%"></span></div>
                                        @else
                                            <span class="text-xs text-gray-500">Suppressed (small cohort or complement)</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-gray-500">One final maximum reach is used per eligible subject and view. Suppressed bands and complementary remainders are withheld rather than represented as zero.</p>
            </x-filament::section>
        @else
            @if ($snapshotUrl !== null || $result->bins !== [] || $result->elements !== [])
                @include('filament-signals::partials.heatmap-canvas', [
                    'result' => $result,
                    'snapshotUrl' => $snapshotUrl,
                    'opacity' => $opacity,
                ])
            @endif
            @include('filament-signals::partials.heatmap-elements', ['result' => $result])
        @endif
    @endif
</x-filament-panels::page>
