<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Testing\TestResponse;

uses(SignalsTestCase::class);

function boundaryTestProperty(string $slug, string $currency = 'MYR'): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Boundary ' . $slug,
        'slug' => 'boundary-' . $slug,
        'write_key' => 'boundary-write-' . $slug,
        'currency' => $currency,
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 */
function postBoundarySignedOutcome(object $test, array $payload, string $secret, ?int $timestamp = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $timestamp ??= time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    return $test->call(
        'POST',
        '/api/signals/collect/server-outcome',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNALS_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_SIGNALS_SIGNATURE' => 'sha256=' . $signature,
        ],
        $body,
    );
}

it('keeps browser and trusted idempotency keys in separate namespaces', function (): void {
    $property = boundaryTestProperty('preempt');

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        'event_name' => 'custom.preempted',
        'idempotency_key' => 'known-outcome-1',
    ])->assertAccepted();

    $event = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'idempotency_key' => 'known-outcome-1',
        'revenue_minor' => 10000,
    ], trusted: true);

    expect($event->event_name)->toBe('order.paid')
        ->and($event->revenue_minor)->toBe(10000)
        ->and($event->ingestion_source)->toBe('trusted')
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(2);
});

it('does not let a trusted key suppress a later browser event', function (): void {
    $property = boundaryTestProperty('reverse');

    $trusted = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'idempotency_key' => 'shared-key-9',
        'revenue_minor' => 5000,
    ], trusted: true);

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        'event_name' => 'custom.preempted',
        'idempotency_key' => 'shared-key-9',
    ])->assertAccepted();

    $events = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->get();

    expect($events)->toHaveCount(2)
        ->and($trusted->ingestion_source)->toBe('trusted')
        ->and($events->where('ingestion_source', 'browser'))->toHaveCount(1);
});

it('deduplicates browser retries within the browser namespace', function (): void {
    $property = boundaryTestProperty('browser-retry');

    $payload = [
        'write_key' => $property->write_key,
        'event_name' => 'custom.retry',
        'session_identifier' => 'browser-retry-session',
        'idempotency_key' => 'browser-key-1',
        'path' => '/retry',
    ];

    $first = $this->postJson('/api/signals/collect/browser-event', $payload)->assertAccepted();
    $second = $this->postJson('/api/signals/collect/browser-event', $payload)->assertAccepted();

    expect($second->json('data.event_id'))->toBe($first->json('data.event_id'))
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(1);
});

it('deduplicates trusted retries within the trusted namespace', function (): void {
    $property = boundaryTestProperty('trusted-retry');

    $payload = [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'idempotency_key' => 'trusted-key-1',
        'revenue_minor' => 10000,
    ];

    $first = app(IngestSignalEvent::class)->handle($property, $payload, trusted: true);
    $second = app(IngestSignalEvent::class)->handle($property, $payload, trusted: true);

    expect($second->id)->toBe($first->id)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(1);
});

it('deduplicates signed trusted HTTP retries without touching the browser namespace', function (): void {
    $property = boundaryTestProperty('signed-retry');
    $secret = 'boundary-signed-secret-with-enough-entropy';
    config()->set('signals.ingestion.trusted.secret', $secret);

    $payload = [
        'write_key' => $property->write_key,
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'idempotency_key' => 'signed-key-1',
        'transaction_id' => 'txn-signed-1',
        'revenue_minor' => 10000,
        'currency' => 'MYR',
    ];

    $timestamp = time();
    postBoundarySignedOutcome($this, $payload, $secret, $timestamp)->assertAccepted();
    postBoundarySignedOutcome($this, $payload, $secret, $timestamp + 1)->assertAccepted();

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        'event_name' => 'custom.preempted',
        'idempotency_key' => 'signed-key-1',
    ])->assertAccepted();

    $events = SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->get();

    expect($events)->toHaveCount(2)
        ->and($events->where('ingestion_source', 'trusted'))->toHaveCount(1)
        ->and($events->where('ingestion_source', 'browser'))->toHaveCount(1);
});

it('accepts signed trusted outcomes when transaction, revenue and currency are omitted', function (): void {
    $property = boundaryTestProperty('trusted-optional-fields', 'USD');
    $secret = 'trusted-optional-fields-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);
    $base = [
        'write_key' => $property->write_key,
        'event_name' => 'network.conversion.recorded',
        'event_category' => 'conversion',
        'idempotency_key' => 'doc-mismatch-1',
        'occurred_at' => '2026-12-23T05:00:00Z',
        'properties' => [],
    ];

    postBoundarySignedOutcome($this, $base, $secret)->assertAccepted();
    $first = SignalEvent::query()->withoutOwnerScope()->where('idempotency_key', 'doc-mismatch-1')->sole();

    expect($first->currency)->toBe('USD')
        ->and($first->revenue_minor)->toBe(0)
        ->and($first->refunded_minor)->toBe(0)
        ->and($first->source_event_id)->toBeNull()
        ->and($first->properties['transaction_id'] ?? null)->toBeNull();

    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'doc-mismatch-2', 'transaction_id' => 'doc-tx-2', 'revenue_minor' => 0], $secret)->assertAccepted();
    $second = SignalEvent::query()->withoutOwnerScope()->where('idempotency_key', 'doc-mismatch-2')->sole();

    expect($second->currency)->toBe('USD')
        ->and($second->source_event_id)->toBe('doc-tx-2')
        ->and($second->properties['transaction_id'] ?? null)->toBe('doc-tx-2');

    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'doc-mismatch-3', 'revenue_minor' => 1234], $secret)->assertAccepted();
    $third = SignalEvent::query()->withoutOwnerScope()->where('idempotency_key', 'doc-mismatch-3')->sole();

    expect($third->currency)->toBe('USD')
        ->and($third->revenue_minor)->toBe(1234);
});

it('accepts signed trusted batch events without optional financial fields', function (): void {
    $property = boundaryTestProperty('trusted-batch-optional-fields', 'USD');
    $secret = 'trusted-batch-optional-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);
    $payload = [
        'write_key' => $property->write_key,
        'events' => [
            [
                'event_name' => 'network.conversion.recorded',
                'event_category' => 'conversion',
                'idempotency_key' => 'batch-optional-1',
                'revenue_minor' => 0,
            ],
            [
                'event_name' => 'page_view',
                'event_category' => 'page_view',
                'idempotency_key' => 'batch-optional-2',
            ],
        ],
    ];
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    $this->call('POST', '/api/signals/collect/server-batch', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp,
        'HTTP_X_SIGNALS_SIGNATURE' => $signature,
    ], $body)
        ->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')
        ->assertJsonPath('receipts.1.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);
    $events = SignalEvent::query()->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->orderBy('idempotency_key')
        ->get();

    expect($events)->toHaveCount(2)
        ->and($events->firstWhere('idempotency_key', 'batch-optional-1')?->currency)->toBe('USD')
        ->and($events->firstWhere('idempotency_key', 'batch-optional-1')?->revenue_minor)->toBe(0)
        ->and($events->firstWhere('idempotency_key', 'batch-optional-1')?->properties['transaction_id'] ?? null)->toBeNull()
        ->and($events->firstWhere('idempotency_key', 'batch-optional-2')?->currency)->toBe('USD');
});

it('normalizes signed trusted monetary inputs and rejects invalid amounts over HTTP', function (): void {
    $property = boundaryTestProperty('trusted-monetary-validation', 'USD');
    $secret = 'trusted-monetary-validation-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);
    $base = [
        'write_key' => $property->write_key,
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
    ];

    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'negative-int', 'revenue_minor' => -50], $secret)->assertAccepted();
    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'signed-string', 'revenue_minor' => '+0015900'], $secret)->assertAccepted();
    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'whitespace-string', 'revenue_minor' => ' 250 '], $secret)->assertAccepted();
    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'explicit-nulls', 'transaction_id' => null, 'revenue_minor' => null, 'currency' => null], $secret)->assertAccepted();
    postBoundarySignedOutcome($this, [
        ...$base,
        'event_name' => 'order.refunded',
        'event_category' => 'refund',
        'idempotency_key' => 'refund-optional-revenue',
        'refunded_minor' => 500,
    ], $secret)->assertAccepted();

    foreach ([true, 12.5, '1e2', '12.0', '99999999999999999999999'] as $index => $invalid) {
        postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'invalid-' . $index, 'revenue_minor' => $invalid], $secret)
            ->assertUnprocessable();
    }

    $events = SignalEvent::query()->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->orderBy('idempotency_key')
        ->get();

    expect($events)->toHaveCount(5)
        ->and($events->firstWhere('idempotency_key', 'negative-int')?->revenue_minor)->toBe(0)
        ->and($events->firstWhere('idempotency_key', 'signed-string')?->revenue_minor)->toBe(15900)
        ->and($events->firstWhere('idempotency_key', 'whitespace-string')?->revenue_minor)->toBe(250)
        ->and($events->firstWhere('idempotency_key', 'explicit-nulls')?->revenue_minor)->toBe(0)
        ->and($events->firstWhere('idempotency_key', 'explicit-nulls')?->currency)->toBe('USD')
        ->and($events->firstWhere('idempotency_key', 'explicit-nulls')?->source_event_id)->toBeNull()
        ->and($events->firstWhere('idempotency_key', 'refund-optional-revenue')?->refunded_minor)->toBe(500)
        ->and($events->firstWhere('idempotency_key', 'refund-optional-revenue')?->revenue_minor)->toBe(0)
        ->and($events->firstWhere('idempotency_key', 'refund-optional-revenue')?->currency)->toBe('USD');
});

it('rejects foreign-currency trusted outcomes on signed single and batch endpoints', function (): void {
    $property = boundaryTestProperty('trusted-foreign-currency', 'USD');
    $secret = 'trusted-foreign-currency-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);
    $base = [
        'write_key' => $property->write_key,
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'revenue_minor' => 1000,
        'currency' => 'EUR',
    ];

    postBoundarySignedOutcome($this, [...$base, 'idempotency_key' => 'foreign-single'], $secret)->assertUnprocessable();

    $batchPayload = [
        'write_key' => $property->write_key,
        'events' => [[...$base, 'idempotency_key' => 'foreign-batch']],
    ];
    $body = json_encode($batchPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    $this->call('POST', '/api/signals/collect/server-batch', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp,
        'HTTP_X_SIGNALS_SIGNATURE' => $signature,
    ], $body)
        ->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'rejected')
        ->assertJsonPath('receipts.0.code', 'invalid_event');

    expect(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(0);
});

it('stores the ingestion boundary on every ingested event', function (): void {
    $property = boundaryTestProperty('boundary-stored');

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        'event_name' => 'custom.boundary',
    ])->assertAccepted();

    $trusted = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
    ], trusted: true);

    $browser = SignalEvent::query()->withoutOwnerScope()
        ->where('tracked_property_id', $property->id)
        ->where('event_name', 'custom.boundary')
        ->firstOrFail();

    expect($browser->ingestion_source)->toBe('browser')
        ->and($trusted->ingestion_source)->toBe('trusted');
});
