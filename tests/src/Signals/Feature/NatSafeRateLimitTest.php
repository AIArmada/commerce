<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

uses(SignalsTestCase::class);

function natRateLimitProperty(string $writeKey): TrackedProperty
{
    $owner = User::query()->create([
        'name' => 'NAT Rate Limit Owner ' . $writeKey,
        'email' => $writeKey . '@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'NAT Rate Limit ' . $writeKey,
        'slug' => 'nat-' . $writeKey,
        'write_key' => $writeKey,
    ]);
    $property->assignOwner($owner)->save();

    return $property;
}

afterEach(function (): void {
    TrustProxies::at([]);
    SymfonyRequest::setTrustedProxies([], SymfonyRequest::HEADER_X_FORWARDED_FOR);
});

it('keys the browser IP ceiling by CF-Connecting-IP only from trusted proxies', function (): void {
    natRateLimitProperty('nat-cf-ip-key');
    config()->set('signals.ingestion.browser.actor_rate_limit_per_minute', 1000);
    config()->set('signals.ingestion.browser.ip_ceiling_per_minute', 1);
    config()->set('signals.ingestion.browser.property_rate_limit_per_minute', 100);

    TrustProxies::at(['10.0.0.1']);

    $payload = ['write_key' => 'nat-cf-ip-key', 'event_name' => 'custom.clicked'];

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeader('CF-Connecting-IP', '198.51.100.10')
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertAccepted();

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeader('CF-Connecting-IP', '198.51.100.11')
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertAccepted();

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->withHeader('CF-Connecting-IP', '198.51.100.10')
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertStatus(429);

    TrustProxies::at([]);
    SymfonyRequest::setTrustedProxies([], SymfonyRequest::HEADER_X_FORWARDED_FOR);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->withHeader('CF-Connecting-IP', '198.51.100.90')
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertAccepted();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
        ->withHeader('CF-Connecting-IP', '198.51.100.91')
        ->postJson('/api/signals/collect/browser-event', $payload)
        ->assertStatus(429);
});

it('isolates actor buckets behind the same NAT IP and still enforces IP ceiling and property cap', function (): void {
    natRateLimitProperty('nat-actor-key');
    config()->set('signals.ingestion.browser.actor_rate_limit_per_minute', 2);
    config()->set('signals.ingestion.browser.ip_ceiling_per_minute', 5);
    config()->set('signals.ingestion.browser.property_rate_limit_per_minute', 100);

    $base = ['REMOTE_ADDR' => '203.0.113.77'];

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-actor-key',
        'event_name' => 'custom.clicked',
        'session_identifier' => 'sess-actor-a',
    ])->assertAccepted();

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-actor-key',
        'event_name' => 'custom.clicked',
        'session_identifier' => 'sess-actor-a',
    ])->assertAccepted();

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-actor-key',
        'event_name' => 'custom.clicked',
        'session_identifier' => 'sess-actor-a',
    ])->assertStatus(429);

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-actor-key',
        'event_name' => 'custom.clicked',
        'anonymous_id' => 'anon-actor-b',
    ])->assertAccepted();

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-batch', [
        'write_key' => 'nat-actor-key',
        'events' => [
            ['event_name' => 'custom.clicked', 'session_identifier' => 'sess-actor-c'],
            ['event_name' => 'custom.clicked', 'session_identifier' => 'sess-actor-c'],
        ],
    ])->assertAccepted();

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-actor-key',
        'event_name' => 'custom.clicked',
        'session_identifier' => 'sess-actor-d',
    ])->assertStatus(429);
});

it('buckets stateless external_id-only actors by external id', function (): void {
    natRateLimitProperty('nat-external-key');
    config()->set('signals.ingestion.browser.actor_rate_limit_per_minute', 1);
    config()->set('signals.ingestion.browser.ip_ceiling_per_minute', 100);
    config()->set('signals.ingestion.browser.property_rate_limit_per_minute', 100);

    $base = ['REMOTE_ADDR' => '203.0.113.88'];

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-external-key',
        'event_name' => 'custom.clicked',
        'external_id' => 'ext-actor-a',
    ])->assertAccepted();

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-external-key',
        'event_name' => 'custom.clicked',
        'external_id' => 'ext-actor-a',
    ])->assertStatus(429);

    $this->withServerVariables($base)->postJson('/api/signals/collect/browser-event', [
        'write_key' => 'nat-external-key',
        'event_name' => 'custom.clicked',
        'external_id' => 'ext-actor-b',
    ])->assertAccepted();
});

it('uses ip_ceiling_per_minute and a hashed resolved client IP in the signals-collect middleware limiter', function (): void {
    config()->set('signals.ingestion.browser.ip_ceiling_per_minute', 15000);
    config()->set('signals.ingestion.browser.property_rate_limit_per_minute', 30000);

    SymfonyRequest::setTrustedProxies(['10.0.0.2'], SymfonyRequest::HEADER_X_FORWARDED_FOR);

    $request = Request::create('/api/signals/collect/browser-event', 'POST', ['write_key' => 'mw-key'], [], [], [
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.55',
    ]);

    $limiter = RateLimiter::limiter('signals-collect');
    expect($limiter)->not->toBeNull();

    $limits = $limiter($request);
    expect($limits)->toHaveCount(2)
        ->and($limits[0]->maxAttempts)->toBe(15000)
        ->and($limits[0]->key)->toBe('signals:collect:ip:' . hash('sha256', '198.51.100.55'))
        ->and($limits[1]->maxAttempts)->toBe(30000);
});
