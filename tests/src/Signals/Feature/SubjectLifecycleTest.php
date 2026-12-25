<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function subjectLifecycleProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

/** @return array<string, mixed> */
function subjectLifecycleSpatialPayload(): array
{
    return [
        'event_name' => 'custom.engagement.heatmap.point',
        'event_category' => 'engagement',
        'path' => '/catalog',
        'properties' => [
            'page_version' => 'v1',
            'viewport_bucket' => 'desktop',
            'viewport_width' => 1200,
            'viewport_height' => 800,
            'document_width' => 1200,
            'document_height' => 3000,
            'scroll_x' => 0,
            'scroll_y' => 600,
            'x_bp' => 2500,
            'y_bp' => 2667,
            'view_id' => (string) Str::uuid(),
            'rage' => false,
            'dead' => false,
        ],
    ];
}

function subjectLifecycleHeatmapConfig(TrackedProperty $property): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/catalog',
        'page_version' => 'v1',
    ]]);
}

it('does not expose spatial events or pending inbox payloads in generic subject export', function (): void {
    $property = subjectLifecycleProperty('subject-export-spatial');
    subjectLifecycleHeatmapConfig($property);
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $subjects = app(ManageSignalSubject::class);
    $token = $manage->grant($property->id, 'spatial-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    $ingest->handle($property, ['event_name' => 'custom.subject', 'consent_token' => $token], false);
    $ingest->handle($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token], false);
    $accept->accept($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token, 'idempotency_key' => 'subject-spatial-inbox'], false);
    $accept->accept($property, ['event_name' => 'custom.subject-inbox', 'consent_token' => $token, 'idempotency_key' => 'subject-regular-inbox'], false);

    $events = $subjects->export($property->id, 'spatial-subject', 'events')['records'];
    $inbox = $subjects->export($property->id, 'spatial-subject', 'inbox')['records'];

    expect(array_column($events, 'event_name'))->toBe(['custom.subject'])
        ->and(array_map(static fn (array $record): ?string => is_array($record['payload'] ?? null) ? ($record['payload']['event_name'] ?? null) : null, $inbox))->toBe(['custom.subject-inbox'])
        ->and(json_encode($events))->not->toContain('heatmap')
        ->and(json_encode($inbox))->not->toContain('heatmap')
        ->and(json_encode($inbox))->not->toContain('x_bp')
        ->and(json_encode($inbox))->not->toContain('scroll_y');
});

it('deletes spatial events and inbox rows on subject erasure without queueing projection work', function (): void {
    $property = subjectLifecycleProperty('subject-erase-spatial');
    subjectLifecycleHeatmapConfig($property);
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $subjects = app(ManageSignalSubject::class);
    $token = $manage->grant($property->id, 'spatial-only', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    $ingest->handle($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token], false);
    $accept->accept($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token, 'idempotency_key' => 'erase-spatial-inbox'], false);

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(1)
        ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(1);

    SignalProjectionWork::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->delete();

    $subjects->delete($property->id, 'spatial-only');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalProjectionWork::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and($subjects->export($property->id, 'spatial-only', 'events')['records'])->toBeEmpty();
});
