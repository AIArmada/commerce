<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Persistence\TrustedSignatureReplayStore;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

uses(SignalsTestCase::class);

function createSecureSignalsProperty(object $test, string $writeKey, ?string $domain = null): TrackedProperty
{
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Secure Signals Owner ' . $writeKey,
        'email' => $writeKey . '@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Secure Signals Property ' . $writeKey,
        'slug' => 'secure-' . $writeKey,
        'write_key' => $writeKey,
        'domain' => $domain,
    ]);
    $property->assignOwner($owner)->save();

    return $property;
}

/**
 * @param  array<string, mixed>  $payload
 */
function postSignedSignalsOutcome(object $test, array $payload, string $secret, ?int $timestamp = null, ?string $signature = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $timestamp ??= time();
    $signature ??= hash_hmac('sha256', $timestamp . '.' . $body, $secret);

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

it('rejects financial values and transaction identifiers on the browser route', function (): void {
    createSecureSignalsProperty($this, 'browser-financial-key');

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'browser-financial-key',
        'event_name' => 'checkout_progressed',
        'revenue_minor' => 12_500,
        'properties' => [
            'transaction_id' => 'txn-untrusted',
        ],
    ])->assertUnprocessable();

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'browser-financial-key',
        'event_name' => 'checkout_progressed',
        'refunded_minor' => 100,
    ])->assertUnprocessable();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('rejects oversized and over-nested browser payloads', function (): void {
    createSecureSignalsProperty($this, 'browser-size-key');
    config()->set('signals.ingestion.browser.max_string_bytes', 32);

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'browser-size-key',
        'event_name' => 'custom.large',
        'properties' => [
            'title' => str_repeat('x', 33),
        ],
    ])->assertUnprocessable();

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'browser-size-key',
        'event_name' => 'custom.large',
        'properties' => [
            'title' => str_repeat("\u{1F600}", 9),
        ],
    ])->assertUnprocessable();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('does not treat a forged origin as browser authentication', function (): void {
    createSecureSignalsProperty($this, 'origin-policy-key', 'shop.example.test');

    $this->withHeader('Origin', 'https://shop.example.test')
        ->postJson('/api/signals/collect/browser-event', [
            'write_key' => 'not-a-real-write-key',
            'event_name' => 'page_view',
            'url' => 'https://shop.example.test/products',
        ])
        ->assertNotFound();

    $this->withHeader('Origin', 'https://attacker.example')
        ->postJson('/api/signals/collect/browser-event', [
            'write_key' => 'origin-policy-key',
            'event_name' => 'page_view',
            'url' => 'https://attacker.example/products',
        ])
        ->assertUnprocessable();
});

it('rate limits browser ingestion by property key and client address', function (): void {
    createSecureSignalsProperty($this, 'browser-rate-key');
    config()->set('signals.ingestion.browser.actor_rate_limit_per_minute', 1);

    $payload = [
        'write_key' => 'browser-rate-key',
        'event_name' => 'custom.clicked',
    ];

    $this->postJson('/api/signals/collect/browser-event', $payload)->assertAccepted();
    $this->postJson('/api/signals/collect/browser-event', $payload)->assertStatus(429);
});

it('applies the property limit across distinct client addresses', function (): void {
    createSecureSignalsProperty($this, 'browser-property-rate-key');
    config()->set('signals.ingestion.browser.actor_rate_limit_per_minute', 100);
    config()->set('signals.ingestion.browser.ip_ceiling_per_minute', 100);
    config()->set('signals.ingestion.browser.property_rate_limit_per_minute', 1);

    $payload = [
        'write_key' => 'browser-property-rate-key',
        'event_name' => 'custom.clicked',
    ];

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertAccepted();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertStatus(429);
});

it('validates browser payload limits before looking up the write key', function (): void {
    config()->set('signals.ingestion.browser.max_string_bytes', 16);

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'missing-write-key',
        'event_name' => 'custom.large',
        'properties' => [
            'title' => str_repeat('x', 32),
        ],
    ])->assertUnprocessable();
});

it('applies the public abuse validator to identify and geolocation payloads', function (): void {
    createSecureSignalsProperty($this, 'public-abuse-key');

    $this->postJson('/api/signals/collect/identify', [
        'write_key' => 'public-abuse-key',
        'anonymous_id' => 'anonymous-abuse-id',
        'revenue_minor' => 100,
    ])->assertUnprocessable();

    $this->postJson('/api/signals/collect/geo', [
        'write_key' => 'public-abuse-key',
        'session_identifier' => 'session-abuse-id',
        'latitude' => 3.14,
        'longitude' => 101.68,
        'revenue_minor' => 100,
    ])->assertUnprocessable();
});

it('puts all public collect endpoints behind the named throttle', function (): void {
    foreach (['identify', 'browser-event', 'browser-batch', 'pageview', 'geo'] as $endpoint) {
        expect(Route::getRoutes()->getByName('signals.collect.' . $endpoint)?->gatherMiddleware())
            ->toContain('throttle:signals-collect');
    }
});

it('requires a valid trusted signature and rejects replayed requests', function (): void {
    $property = createSecureSignalsProperty($this, 'trusted-signature-key');
    $secret = 'trusted-signals-secret-with-enough-entropy';
    config()->set('signals.ingestion.trusted.secret', $secret);

    $payload = [
        'write_key' => 'trusted-signature-key',
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'idempotency_key' => 'order-paid-1001',
        'transaction_id' => 'txn-1001',
        'revenue_minor' => 45_900,
        'currency' => 'myr',
        'properties' => [
            'order_number' => 'ORD-1001',
        ],
    ];

    postSignedSignalsOutcome($this, $payload, $secret, signature: str_repeat('0', 64))
        ->assertUnauthorized();

    $timestamp = time();
    postSignedSignalsOutcome($this, $payload, $secret, $timestamp)
        ->assertAccepted()
        ->assertJsonPath('data.tracked_property_id', $property->id);

    postSignedSignalsOutcome($this, $payload, $secret, $timestamp)
        ->assertStatus(409);

    $event = SignalEvent::query()->withoutOwnerScope()->firstOrFail();

    expect($event->source_event_id)->toBe('txn-1001')
        ->and($event->revenue_minor)->toBe(45_900)
        ->and($event->currency)->toBe('MYR')
        ->and($event->properties['transaction_id'] ?? null)->toBe('txn-1001');
});

it('deduplicates separately signed trusted retries by idempotency key', function (): void {
    createSecureSignalsProperty($this, 'trusted-idempotency-key');
    $secret = 'second-trusted-signals-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);

    $payload = [
        'write_key' => 'trusted-idempotency-key',
        'event_name' => 'order.refunded',
        'event_category' => 'refund',
        'idempotency_key' => 'refund-2002',
        'transaction_id' => 'refund-txn-2002',
        'revenue_minor' => 0,
        'refunded_minor' => 9_900,
        'currency' => 'MYR',
    ];

    $timestamp = time();
    postSignedSignalsOutcome($this, $payload, $secret, $timestamp)->assertAccepted();
    postSignedSignalsOutcome($this, $payload, $secret, $timestamp + 1)->assertAccepted();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1)
        ->and(SignalEvent::query()->withoutOwnerScope()->firstOrFail()->refunded_minor)->toBe(9_900);
});

it('rejects array write keys without failing in throttle middleware', function (): void {
    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => ['invalid'],
        'event_name' => 'custom.clicked',
    ])->assertUnprocessable();

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('reserves a signed request atomically until its timestamp expires', function (): void {
    $store = app(TrustedSignatureReplayStore::class);
    $timestamp = (string) time();
    $signature = hash('sha256', 'replay-test');

    expect($store->reserve($timestamp, $signature, 600))->toBeTrue()
        ->and($store->reserve($timestamp, $signature, 600))->toBeFalse();
});

it('uses the default cache store when the limiter store is blank', function (): void {
    config()->set('cache.limiter', '');

    $store = app(TrustedSignatureReplayStore::class);
    $timestamp = (string) time();
    $signature = hash('sha256', 'blank-limiter-store');

    expect($store->reserve($timestamp, $signature, 600))->toBeTrue()
        ->and($store->reserve($timestamp, $signature, 600))->toBeFalse();
});

it('rejects unsigned query parameters on both trusted routes before reserving their signature', function (): void {
    $property = createSecureSignalsProperty($this, 'signed-body-only');
    $secret = 'signed-body-only-secret';
    config()->set('signals.ingestion.trusted.secret', $secret);
    $event = [
        'event_name' => 'order.paid', 'event_category' => 'conversion',
        'idempotency_key' => 'signed-body-payment', 'transaction_id' => 'signed-body-payment',
        'revenue_minor' => 100, 'currency' => 'MYR',
    ];

    foreach (['server-outcome', 'server-batch'] as $endpoint) {
        $payload = $endpoint === 'server-batch'
            ? ['write_key' => $property->write_key, 'events' => [$event]]
            : ['write_key' => $property->write_key, ...$event];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $headers = [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNALS_SIGNATURE' => hash_hmac('sha256', $timestamp . '.' . $body, $secret),
        ];
        $uri = '/api/signals/collect/' . $endpoint;

        $this->call('POST', $uri . '?revenue_minor=999999', [], [], [], $headers, $body)->assertUnprocessable();
        $this->call('POST', $uri, [], [], [], $headers, $body)->assertAccepted();
    }

    expect(SignalEvent::query()->withoutOwnerScope()->sum('revenue_minor'))->toEqual(100);
});

it('rejects oversized trusted bodies before performing signature verification', function (): void {
    config()->set('signals.ingestion.trusted.secret', 'body-limit-secret');
    config()->set('signals.ingestion.trusted.max_bytes', 1024);
    config()->set('signals.ingestion.batch.max_bytes', 1024);
    $body = json_encode(['oversized' => str_repeat('x', 2048)], JSON_THROW_ON_ERROR);

    foreach (['server-outcome', 'server-batch'] as $endpoint) {
        $this->call('POST', '/api/signals/collect/' . $endpoint, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body)->assertUnprocessable();
    }
});
