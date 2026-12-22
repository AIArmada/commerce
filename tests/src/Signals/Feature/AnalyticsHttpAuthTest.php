<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\Http\Middleware\EnsureSignalsHttpFeatureEnabled;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function withMissingLoginRedirectCallback(callable $callback): void
{
    $getter = Closure::bind(static fn (): mixed => self::$redirectToCallback, null, Authenticate::class);
    $setter = Closure::bind(static function (mixed $value): void {
        self::$redirectToCallback = $value;
    }, null, Authenticate::class);
    $previous = $getter();
    Authenticate::redirectUsing(static fn (): string => route('login'));

    try {
        $callback();
    } finally {
        $setter($previous);
    }
}

it('returns private json 404 before authentication when analytics or export flags are disabled', function (): void {
    expect(Route::has('login'))->toBeFalse();

    config()->set('signals.http.analytics_enabled', false);
    config()->set('signals.http.exports_enabled', false);

    $user = User::query()->firstOrFail();
    $id = (string) Str::uuid7();
    $endpoints = [
        ['POST', '/api/signals/analytics/query', []],
        ['GET', '/api/signals/analytics/exports', []],
        ['POST', '/api/signals/analytics/exports', []],
        ['GET', "/api/signals/analytics/exports/{$id}/download", []],
        ['GET', '/api/signals/analytics/schedules', []],
        ['POST', '/api/signals/analytics/schedules', []],
        ['DELETE', "/api/signals/analytics/schedules/{$id}", []],
    ];

    withMissingLoginRedirectCallback(function () use ($endpoints, $user): void {
        foreach (['text/html', '*/*'] as $accept) {
            foreach ($endpoints as [$method, $uri, $payload]) {
                auth()->forgetGuards();
                $response = $this->withHeader('Accept', $accept)->call($method, $uri, $payload);
                $response->assertNotFound()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertHeader('Cache-Control', 'no-store, private')
                    ->assertExactJson(['message' => 'Not Found.']);

                $authenticated = $this->actingAs($user)->withHeader('Accept', $accept)->call($method, $uri, $payload);
                $authenticated->assertNotFound()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertHeader('Cache-Control', 'no-store, private')
                    ->assertExactJson(['message' => 'Not Found.']);
            }
        }
    });
});

it('returns private json 401 without redirecting when enabled endpoints are unauthenticated', function (): void {
    expect(Route::has('login'))->toBeFalse();

    config()->set('signals.http.analytics_enabled', true);
    config()->set('signals.http.exports_enabled', true);

    withMissingLoginRedirectCallback(function (): void {
        foreach (['text/html', '*/*', 'application/json'] as $accept) {
            foreach ([
                ['POST', '/api/signals/analytics/query'],
                ['GET', '/api/signals/analytics/exports'],
                ['GET', '/api/signals/analytics/schedules'],
            ] as [$method, $uri]) {
                $response = $this->withHeader('Accept', $accept)->call($method, $uri);
                $response->assertUnauthorized()
                    ->assertHeader('Content-Type', 'application/json')
                    ->assertHeader('Cache-Control', 'no-store, private')
                    ->assertExactJson(['message' => 'Unauthenticated.']);
            }
        }
    });
});

it('honors single and array analytics_guard configuration and binds the active guard for authorization', function (): void {
    config()->set('auth.guards.analytics_api', [
        'driver' => 'session',
        'provider' => 'users',
    ]);
    config()->set('signals.http.analytics_enabled', true);

    $property = TrackedProperty::query()->create(['name' => 'Guard API', 'slug' => 'guard-api', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();
    $payload = [
        'from' => '2026-10-01',
        'until' => '2026-10-01',
        'property_id' => $property->id,
        'settings' => ['metric' => 'count', 'dimensions' => []],
    ];

    Gate::define(SignalPermission::ReportView, static fn (User $actor): bool => $actor->is($user));

    config()->set('signals.http.analytics_guard', 'analytics_api');
    $this->actingAs($user, 'web')->postJson('/api/signals/analytics/query', $payload)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);

    Auth::forgetGuards();
    $this->actingAs($user, 'analytics_api')->postJson('/api/signals/analytics/query', $payload)
        ->assertOk()
        ->assertJsonPath('rows.0.value', '0');

    config()->set('signals.http.analytics_guard', ['analytics_api', 'web']);
    Auth::forgetGuards();
    $this->actingAs($user, 'web')->postJson('/api/signals/analytics/query', $payload)
        ->assertOk()
        ->assertJsonPath('rows.0.value', '0');

    Auth::forgetGuards();
    $this->actingAs($user, 'analytics_api')->postJson('/api/signals/analytics/query', $payload)
        ->assertOk()
        ->assertJsonPath('rows.0.value', '0');
});

it('rejects unsupported feature flag names in EnsureSignalsHttpFeatureEnabled', function (): void {
    expect(static fn (): string => EnsureSignalsHttpFeatureEnabled::for('unknown_flag'))
        ->toThrow(InvalidArgumentException::class);
});
