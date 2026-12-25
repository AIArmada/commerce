<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('uses the same event declaration for immediate and deferred ingestion', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Catalog', 'slug' => 'catalog', 'currency' => 'MYR']);
    config()->set('signals.ingestion.event_definitions', [
        'custom.video.completed' => [
            'producer' => 'video', 'sources' => ['trusted'],
            'properties' => [
                'duration' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => true],
                'campaign_label' => ['type' => 'string', 'sensitivity' => 'marketing'],
                'secret_value' => ['type' => 'string', 'sensitivity' => 'prohibited'],
            ],
        ],
    ]);
    config()->set('signals.ingestion.unknown_event_policy', 'reject');
    $payload = ['event_name' => 'custom.video.completed', 'properties' => ['duration' => 12]];
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);

    expect(app(EventCatalog::class)->definitions())->toHaveKey('custom.video.completed')
        ->and(fn () => $ingest->handle($property, $payload, false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accept->accept($property, ['event_name' => 'custom.unknown', 'idempotency_key' => 'bad'], true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, [...$payload, 'properties' => ['duration' => '12']], true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accept->accept($property, [...$payload, 'properties' => ['duration' => 12, 'secret_value' => 'private'], 'idempotency_key' => 'bad'], true))->toThrow(InvalidArgumentException::class)
        ->and($ingest->handle($property, $payload, true)->properties)->toBe(['duration' => 12])
        ->and($accept->accept($property, [...$payload, 'idempotency_key' => 'good'], true)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(2);
});

it('bounds engagement payloads and strips unrelated values before immediate or deferred storage', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Engagement catalog', 'slug' => 'engagement-catalog', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $payload = [
        'event_name' => 'custom.engagement.form_start',
        'properties' => ['interaction_key' => 'signup', 'title' => 'private form value'],
    ];

    expect($ingest->handle($property, $payload, false)->properties)->toBe(['interaction_key' => 'signup'])
        ->and(fn () => $accept->accept($property, [...$payload, 'properties' => ['interaction_key' => 'email@example.test'], 'idempotency_key' => 'invalid-marker'], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.engagement.search_empty', 'properties' => ['result_count' => 1]], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.engagement.media_progress', 'properties' => ['interaction_key' => 'intro', 'depth_percent' => 32]], false))->toThrow(InvalidArgumentException::class)
        ->and($accept->accept($property, [...$payload, 'idempotency_key' => 'engagement-marker'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'engagement-marker')->sole()->properties)->toBe(['interaction_key' => 'signup']);
});

it('validates engagement scroll milestones and keeps only depth_percent', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Scroll catalog', 'slug' => 'scroll-catalog', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $plain = ['event_name' => 'custom.engagement.scroll', 'event_category' => 'engagement', 'properties' => ['depth_percent' => 25]];
    $attributed = [...$plain, 'properties' => ['depth_percent' => 50, 'viewport_class' => 'mobile', 'extra' => 'not-declared']];

    expect(app(EventCatalog::class)->definitions())->not->toHaveKey('custom.engagement.heatmap_scroll')
        ->and(app(EventCatalog::class)->definitions())->not->toHaveKey('custom.engagement.heatmap_click')
        ->and(app(EventCatalog::class)->propertyKeys('custom.engagement.scroll'))->toBe(['depth_percent'])
        ->and($ingest->handle($property, $plain, false)->properties)->toBe(['depth_percent' => 25])
        ->and($ingest->handle($property, $attributed, false)->properties)->toBe(['depth_percent' => 50])
        ->and($accept->accept($property, [...$attributed, 'idempotency_key' => 'scroll-attributed'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'scroll-attributed')->sole()->properties)->toEqual(['depth_percent' => 50]);

    expect($ingest->handle($property, [
        'event_name' => 'custom.engagement.scroll',
        'event_category' => 'engagement',
        'properties' => ['depth_percent' => 75, 'viewport_class' => 'tablet'],
    ], false)->properties)->toBe(['depth_percent' => 75])
        ->and(fn () => $ingest->handle($property, [
            'event_name' => 'custom.engagement.scroll',
            'event_category' => 'engagement',
            'properties' => ['depth_percent' => 75, 'page_version' => 'v1'],
        ], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accept->accept($property, [
            'event_name' => 'custom.engagement.scroll',
            'event_category' => 'engagement',
            'idempotency_key' => 'scroll-spatial-prop',
            'properties' => ['depth_percent' => 75, 'page_version' => 'invalid/version'],
        ], false))->toThrow(InvalidArgumentException::class);

    foreach ([
        ['depth_percent' => 0],
        ['depth_percent' => 30],
        ['depth_percent' => 101],
        ['depth_percent' => '25'],
        [],
    ] as $invalid) {
        $payload = ['event_name' => 'custom.engagement.scroll', 'event_category' => 'engagement', 'properties' => $invalid];
        expect(fn () => $ingest->handle($property, $payload, false))->toThrow(InvalidArgumentException::class);
    }

    expect($ingest->handle($property, [
        'event_name' => 'custom.engagement.scroll',
        'event_category' => 'engagement',
        'properties' => ['depth_percent' => 100, 'extra' => 'not-declared'],
    ], false)->properties)->toBe(['depth_percent' => 100]);

    expect(fn () => $accept->accept($property, [
        'event_name' => 'custom.engagement.scroll',
        'event_category' => 'engagement',
        'idempotency_key' => 'scroll-invalid',
        'properties' => ['depth_percent' => 101],
    ], false))->toThrow(InvalidArgumentException::class);
});

it('validates reserved mobile metadata and keeps only the declared lifecycle properties', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Mobile catalog', 'slug' => 'mobile-catalog', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $metadata = ['client_origin' => 'mobile', 'client_platform' => 'ios', 'app_version' => '1.0.0', 'app_build' => '42'];
    $screen = ['event_name' => 'custom.mobile.screen', 'event_category' => 'screen_view', 'properties' => [...$metadata, 'screen' => 'catalog', 'title' => 'private content', 'client_family' => 'forged', 'client_transport' => 'forged']];
    $expected = [...$metadata, 'client_family' => 'mobile', 'client_transport' => 'api', 'screen' => 'catalog'];

    expect($ingest->handle($property, $screen, false)->properties)->toEqual($expected)
        ->and(fn () => $ingest->handle($property, [...$screen, 'properties' => [...$metadata, 'screen' => 'https://example.test/user']], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.mobile.unregistered', 'properties' => $metadata], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.mobile.network', 'properties' => [...$metadata, 'network_type' => 'private-ssid']], false))->toThrow(InvalidArgumentException::class)
        ->and(app(AcceptSignalInbox::class)->accept($property, [...$screen, 'idempotency_key' => 'mobile-screen'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'mobile-screen')->sole()->properties)->toEqual($expected);
});

it('rejects consent-filtered events that cannot satisfy the catalog before durable acceptance', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Restricted catalog', 'slug' => 'restricted-catalog']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'analytics-only', ['analytics'], CarbonImmutable::now()->addDay());
    $definitions = config('signals.ingestion.event_definitions');
    $definitions['custom.restricted'] = [
        'producer' => 'test', 'sources' => ['trusted'],
        'properties' => [
            'details' => ['type' => 'object', 'sensitivity' => 'analytics', 'required' => true],
        ],
    ];
    config()->set('signals.ingestion.event_definitions', $definitions);
    $payload = [
        'event_name' => 'custom.restricted',
        'idempotency_key' => 'restricted-invalid',
        'consent_token' => $token,
        'properties' => ['details' => ['campaign' => 'spring']],
    ];
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);

    expect(fn () => $ingest->handle($property, $payload, true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accept->accept($property, $payload, true))->toThrow(InvalidArgumentException::class)
        ->and(SignalInbox::query()->count())->toBe(0)
        ->and($property->events()->count())->toBe(0);

    $valid = [...$payload, 'idempotency_key' => 'restricted-valid', 'properties' => ['details' => ['campaign' => 'spring', 'duration' => 12]]];
    expect($accept->accept($property, $valid, true)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->sole()->properties)->toBe(['details' => ['duration' => 12]]);
});

it('validates reserved browser performance observations and strips arbitrary error content', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Browser metrics', 'slug' => 'browser-metrics']);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $metric = ['metric_name' => 'CLS', 'metric_value' => 125, 'metric_unit' => 'cls_milli', 'release_version' => 'release-42'];
    $payload = ['event_name' => 'custom.performance.metric', 'properties' => [...$metric, 'title' => 'private content']];

    expect($ingest->handle($property, $payload, false)->properties)->toEqual($metric);

    foreach ([['metric_name' => 'unregistered'], ['metric_unit' => 'ms'], ['metric_value' => -1], ['metric_value' => 600001], ['release_version' => 'https://example.test/private']] as $invalid) {
        $bad = [...$payload, 'properties' => [...$metric, ...$invalid], 'idempotency_key' => 'invalid-metric'];
        expect(fn () => $ingest->handle($property, $bad, false))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $accept->accept($property, $bad, false))->toThrow(InvalidArgumentException::class);
    }

    $error = ['event_name' => 'custom.performance.error', 'properties' => ['error_kind' => 'resource_error', 'release_version' => 'release-42', 'title' => 'private error message']];
    expect(fn () => $ingest->handle($property, [...$error, 'properties' => ['error_kind' => 'private error message']], false))->toThrow(InvalidArgumentException::class)
        ->and($accept->accept($property, [...$error, 'idempotency_key' => 'resource-error'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'resource-error')->sole()->properties)->toEqual(['error_kind' => 'resource_error', 'release_version' => 'release-42']);
});

it('registers closed feature schemas atomically and generates only client-visible event types', function (): void {
    $catalog = app(EventCatalog::class);
    $fields = ['duration' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => true]];
    $catalog->register('video', ['browser'], ['custom.video.completed' => $fields]);
    $catalog->register('video', ['browser'], ['custom.video.completed' => $fields]);
    $catalog->register('video', ['trusted'], ['video.completed' => $fields]);

    $catalog->assertPayload('custom.video.completed', 'browser', ['duration' => 1]);
    expect($catalog->propertyKeys('custom.video.completed'))->toBe(['duration'])
        ->and(fn () => $catalog->assertPayload('custom.video.completed', 'browser', ['duration' => 1, 'secret' => 'hidden']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->assertPayload('video.completed', 'browser', ['duration' => 1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->register('other', ['browser'], ['custom.new' => [], 'custom.video.completed' => $fields]))->toThrow(InvalidArgumentException::class)
        ->and($catalog->definitions())->not->toHaveKey('custom.new')
        ->and($catalog->clientTypes())->toContain('"custom.video.completed": { "duration": number };')
        ->and($catalog->clientTypes())->not->toContain('"video.completed":');
});

it('accepts bounded mobile transport metadata independently of closed feature properties', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Mobile custom catalog', 'slug' => 'mobile-custom-catalog']);
    $catalog = app(EventCatalog::class);
    $catalog->register('feature', ['browser'], ['custom.feature.completed' => [
        'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => true],
        'interaction_key' => ['type' => 'string', 'sensitivity' => 'analytics'],
    ]]);
    $catalog->register('feature', ['browser'], ['custom.feature.completed' => [
        'interaction_key' => ['required' => false, 'sensitivity' => 'analytics', 'type' => 'string'],
        'result_count' => ['required' => true, 'sensitivity' => 'analytics', 'type' => 'integer'],
    ]]);

    $metadata = ['client_origin' => 'mobile', 'client_platform' => 'android', 'client_family' => 'mobile', 'client_transport' => 'api', 'app_version' => '1.0.0', 'app_build' => '42'];
    $properties = [...$metadata, 'result_count' => 3];
    $payload = ['event_name' => 'custom.feature.completed', 'properties' => $properties];
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);

    expect($catalog->propertyKeys('custom.feature.completed'))->toBe(['interaction_key', 'result_count'])
        ->and($ingest->handle($property, $payload, false)->properties)->toEqual($properties)
        ->and($accept->accept($property, [...$payload, 'idempotency_key' => 'mobile-feature'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'mobile-feature')->sole()->properties)->toEqual($properties);

    foreach ([['app_version' => 'https://private.test'], ['client_platform' => 'unknown'], ['unexpected' => 'private'], ['result_count' => '3'], ['client_origin' => 'web']] as $invalid) {
        expect(fn () => $ingest->handle($property, [...$payload, 'properties' => [...$properties, ...$invalid]], false))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $catalog->assertPayload('custom.feature.completed', 'browser', $metadata))->toThrow(InvalidArgumentException::class)
        ->and($catalog->clientTypes())->toContain('"custom.feature.completed": { "interaction_key"?: string; "result_count": number };');
});

it('treats equivalent config and runtime declarations as identical without widening source or requiredness', function (): void {
    $definitions = config('signals.ingestion.event_definitions');
    $definitions['custom.equivalent'] = [
        'properties' => ['result_count' => ['sensitivity' => 'analytics', 'type' => 'integer']],
        'closed' => true,
        'sources' => ['trusted', 'browser'],
        'producer' => 'feature',
    ];
    config(['signals.ingestion.event_definitions' => $definitions]);

    $catalog = app(EventCatalog::class);
    $catalog->register('feature', ['browser', 'trusted'], ['custom.equivalent' => [
        'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => false],
    ]]);

    expect($catalog->propertyKeys('custom.equivalent'))->toBe(['result_count'])
        ->and(fn () => $catalog->register('feature', ['browser'], ['custom.equivalent' => [
            'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics'],
        ]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $catalog->register('feature', ['browser', 'trusted'], ['custom.equivalent' => [
            'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => true],
        ]]))->toThrow(InvalidArgumentException::class);
});

it('generates a native custom-event type projection without advertising unsupported browser payloads', function (): void {
    $catalog = app(EventCatalog::class);
    $catalog->register('feature', ['browser'], [
        'custom.supported' => [
            'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics', 'required' => true],
            'details' => ['type' => 'object', 'sensitivity' => 'analytics'],
            'query' => ['type' => 'string', 'sensitivity' => 'analytics'],
        ],
        'custom.unsupported' => ['details' => ['type' => 'object', 'sensitivity' => 'analytics', 'required' => true]],
        'feature.browser' => [],
        'custom.engagement.special' => [],
    ]);

    $types = $catalog->clientTypes();
    $mobileTypes = explode('export interface SignalsMobileClientEvents {', $types)[1];
    expect($types)->toContain('"custom.unsupported": { "details": Record<string, unknown> };')
        ->and($mobileTypes)->toContain('"custom.supported": { "result_count": number };')
        ->and($mobileTypes)->not->toContain('"custom.unsupported":')
        ->and($mobileTypes)->not->toContain('"feature.browser":')
        ->and($mobileTypes)->not->toContain('"custom.engagement.special":')
        ->and($mobileTypes)->not->toContain('"query"');
});
