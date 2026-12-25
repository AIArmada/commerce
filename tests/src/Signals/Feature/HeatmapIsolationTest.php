<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Alerts\Api\AlertEventEvaluation;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function heatmapIsolationPoint(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'home-v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 1800,
        'scroll_x' => 0,
        'scroll_y' => 900,
        'x_bp' => 5000,
        'y_bp' => 5000,
        'view_id' => (string) Str::uuid(),
        'rage' => false,
        'dead' => false,
    ], $overrides);
}

it('omits experience observations from deferred alerts, projection work and session/identity mutation while keeping event row alignment', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Isolation', 'slug' => 'heatmap-isolation', 'currency' => 'MYR']);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug, 'origin' => 'https://storefront.example', 'path' => '/', 'page_version' => 'home-v1',
    ]]);
    config()->set('signals.features.alerts.evaluate_on_ingest.enabled', true);

    $alerts = new class implements AlertEventEvaluation
    {
        /** @var list<string> */
        public array $events = [];

        public function afterIngest(string $eventId, string $trackedPropertyId, ?string $ownerType, string | int | null $ownerId): void
        {
            $this->events[] = $eventId;
        }
    };
    app()->instance(AlertEventEvaluation::class, $alerts);

    $manage = app(ManageSignalConsent::class);
    $spatialToken = $manage->grant($property->id, 'spatial', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $pageToken = $manage->grant($property->id, 'page', ['analytics'], CarbonImmutable::now()->addDay());

    $direct = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement', 'path' => '/',
        'consent_token' => $spatialToken, 'properties' => heatmapIsolationPoint(),
    ], false);
    $deferredToken = $manage->grant($property->id, 'deferred', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, [
        0 => [
            'event_name' => 'custom.engagement.heatmap.point', 'event_category' => 'engagement', 'path' => '/',
            'consent_token' => $deferredToken, 'idempotency_key' => 'isolation-point', 'properties' => heatmapIsolationPoint(),
        ],
        1 => [
            'event_name' => 'page_view', 'event_category' => 'page_view', 'path' => '/',
            'anonymous_id' => 'isolation-anonymous', 'session_identifier' => 'isolation-session',
            'consent_token' => $pageToken, 'idempotency_key' => 'isolation-page',
        ],
    ], false);

    expect($receipts[0]['status'])->toBe('pending')
        ->and($receipts[1]['status'])->toBe('pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    $deferred = SignalEvent::query()->where('idempotency_key', 'isolation-point')->sole();
    $page = SignalEvent::query()->where('idempotency_key', 'isolation-page')->sole();

    expect($alerts->events)->toBe([(string) $page->id])
        ->and($alerts->events)->not->toContain((string) $direct->id)
        ->and($alerts->events)->not->toContain((string) $deferred->id)
        ->and($deferred->signal_identity_id)->toBeNull()
        ->and($deferred->signal_session_id)->toBeNull()
        ->and(SignalIdentity::query()->count())->toBe(1)
        ->and(SignalSession::query()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->whereKey($page->id)->exists())->toBeTrue()
        ->and(SignalProjectionWork::query()->whereKey($deferred->id)->exists())->toBeFalse()
        ->and(SignalProjectionWork::query()->whereKey($direct->id)->exists())->toBeFalse();
});
