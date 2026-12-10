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

it('validates reserved mobile metadata and keeps only the declared lifecycle properties', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Mobile catalog', 'slug' => 'mobile-catalog', 'currency' => 'MYR']);
    $ingest = app(IngestSignalEvent::class);
    $metadata = ['client_origin' => 'mobile', 'client_platform' => 'ios', 'app_version' => '1.0.0', 'app_build' => '42'];
    $screen = ['event_name' => 'custom.mobile.screen', 'event_category' => 'screen_view', 'properties' => [...$metadata, 'screen' => 'catalog', 'title' => 'private content']];

    expect($ingest->handle($property, $screen, false)->properties)->toEqual([...$metadata, 'screen' => 'catalog'])
        ->and(fn () => $ingest->handle($property, [...$screen, 'properties' => [...$metadata, 'screen' => 'https://example.test/user']], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.mobile.unregistered', 'properties' => $metadata], false))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $ingest->handle($property, ['event_name' => 'custom.mobile.network', 'properties' => [...$metadata, 'network_type' => 'private-ssid']], false))->toThrow(InvalidArgumentException::class)
        ->and(app(AcceptSignalInbox::class)->accept($property, [...$screen, 'idempotency_key' => 'mobile-screen'], false)['status'])->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->where('idempotency_key', 'mobile-screen')->sole()->properties)->toEqual([...$metadata, 'screen' => 'catalog']);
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
