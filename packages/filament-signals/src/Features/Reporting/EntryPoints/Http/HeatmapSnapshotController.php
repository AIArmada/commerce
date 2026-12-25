<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Http;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotDescriptor;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotRead;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final readonly class HeatmapSnapshotController
{
    public function __construct(
        private PageSnapshotRead $snapshots,
        private HeatmapPagePolicy $pagePolicy,
    ) {}

    public function __invoke(Request $request, mixed ...$parameters): Response
    {
        $snapshot = $request->route('snapshot');

        if (! is_string($snapshot)) {
            abort(404);
        }

        if (! (bool) config('filament-signals.features.heatmaps', true) || ! (bool) config('signals.integrations.browser.heatmaps.enabled', false)) {
            abort(404);
        }

        if (! $request->hasValidSignature() || ! Filament::auth()->check() || ! FilamentGate::allows(SignalPermission::ReportView)) {
            abort(403);
        }

        if (! Str::isUuid($snapshot)) {
            abort(404);
        }

        $property = $request->query('property');

        if (! is_string($property) || ! Str::isUuid($property)) {
            abort(404);
        }

        $descriptor = $this->snapshots->find($snapshot);

        if (! $descriptor instanceof PageSnapshotDescriptor
            || $descriptor->propertyId !== $property
            || ! $descriptor->isReady()) {
            abort(404);
        }

        $trackedProperty = TrackedProperty::query()->forOwner()->whereKey($property)->first();

        if (! $trackedProperty instanceof TrackedProperty) {
            abort(404);
        }

        try {
            $this->pagePolicy->assertApproved($trackedProperty, $descriptor->path, $descriptor->pageVersion);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        $contents = $this->snapshots->image($snapshot);

        if (! is_string($contents) || $contents === '') {
            abort(404);
        }

        return response($contents, 200, [
            'Content-Type' => 'image/png',
            'Content-Length' => (string) mb_strlen($contents, '8bit'),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
