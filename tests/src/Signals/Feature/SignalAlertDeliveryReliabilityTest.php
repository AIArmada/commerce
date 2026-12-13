<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Alerts\Actions\SignalAlertDispatcher;
use AIArmada\Signals\Features\Alerts\Api\AlertRuleAdministration;
use AIArmada\Signals\Features\Alerts\EntryPoints\Jobs\DispatchSignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertDelivery;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\Middleware\VerifyTrustedSignalSignature;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(SignalsTestCase::class);

function createAlertDeliveryRule(array $channels = ['database', 'webhook'], array $inlineDestinations = [
    ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/primary']],
]): SignalAlertRule
{
    config()->set('signals.features.alerts.allow_inline_destinations', true);

    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Alert Delivery Owner',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'secret',
    ]);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Alert Delivery Property',
        'slug' => 'alert-delivery-' . fake()->unique()->numerify('####'),
        'write_key' => fake()->unique()->uuid(),
    ]);

    return SignalAlertRule::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Revenue anomaly',
        'slug' => 'revenue-anomaly-' . fake()->unique()->numerify('####'),
        'metric_key' => 'events',
        'operator' => '>=',
        'threshold' => 1,
        'timeframe_minutes' => 5,
        'cooldown_minutes' => 1,
        'severity' => 'critical',
        'channels' => $channels,
        'destination_keys' => [],
        'inline_destinations' => $inlineDestinations,
    ]);
}

it('persists per-destination deliveries and queues them without doing network work', function (): void {
    Queue::fake();
    config()->set('signals.features.alerts.destinations.webhook', [
        'ops' => ['url' => 'https://alerts.example.test/primary'],
        'backup' => ['url' => 'https://alerts.example.test/backup'],
    ]);

    $rule = createAlertDeliveryRule(inlineDestinations: [
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/primary']],
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/backup']],
    ]);
    $log = app(SignalAlertDispatcher::class)->dispatch($rule, 2.0);

    expect($log->deliveries()->count())->toBe(2)
        ->and($log->delivery_results['webhook']['status'] ?? null)->toBe('queued');

    Queue::assertPushed(DispatchSignalAlertDelivery::class, 2);
    Http::assertNothingSent();
});

it('records HTTP 500 as a failed attempt and duplicate successful jobs are idempotent', function (): void {
    config()->set('signals.features.alerts.destinations.webhook.ops', [
        'url' => 'https://alerts.example.test/primary',
    ]);
    app()->instance(PublicHttpUrlGuard::class, new PublicHttpUrlGuard(
        static fn (string $host): array => $host === 'alerts.example.test' ? ['93.184.216.34'] : [],
    ));
    app()->forgetInstance(SignalAlertDispatcher::class);
    Queue::fake();

    $rule = createAlertDeliveryRule(['database', 'webhook']);
    $log = app(SignalAlertDispatcher::class)->dispatch($rule, 2.0);
    $delivery = SignalAlertDelivery::query()->withoutOwnerScope()->where('signal_alert_log_id', $log->id)->firstOrFail();
    $job = new DispatchSignalAlertDelivery($delivery->id, $delivery->owner_type, $delivery->owner_id);

    Http::fakeSequence()->push([], 500)->push([], 204);
    expect(fn () => $job->handle())->toThrow(RuntimeException::class);

    $delivery->refresh();
    expect($delivery->status)->toBe('failed')
        ->and($delivery->response_status)->toBeNull()
        ->and($delivery->last_error_code)->toBe('http_500');

    $job->handle();
    $job->handle();

    $delivery->refresh();
    expect($delivery->status)->toBe('sent')
        ->and($delivery->attempt_count)->toBe(2);
    Http::assertSentCount(2);
});

it('represents partial destination success independently', function (): void {
    config()->set('signals.features.alerts.destinations.webhook', [
        'ops' => ['url' => 'https://alerts.example.test/primary'],
        'backup' => ['url' => 'https://alerts.example.test/backup'],
    ]);
    app()->instance(PublicHttpUrlGuard::class, new PublicHttpUrlGuard(
        static fn (string $host): array => ['93.184.216.34'],
    ));
    app()->forgetInstance(SignalAlertDispatcher::class);
    Queue::fake();

    $rule = createAlertDeliveryRule(['database', 'webhook'], [
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/primary']],
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/backup']],
    ]);
    $log = app(SignalAlertDispatcher::class)->dispatch($rule, 2.0);
    $deliveries = SignalAlertDelivery::query()->withoutOwnerScope()
        ->where('signal_alert_log_id', $log->id)
        ->orderBy('destination_key')
        ->get();

    Http::fakeSequence()->push([], 204)->push([], 500);
    $first = $deliveries->firstOrFail();
    $second = $deliveries->last();
    (new DispatchSignalAlertDelivery($first->id, $first->owner_type, $first->owner_id))->handle();
    expect(fn () => (new DispatchSignalAlertDelivery($second->id, $second->owner_type, $second->owner_id))->handle())
        ->toThrow(RuntimeException::class);

    $log->refresh();
    expect($log->delivery_results['webhook']['sent'] ?? null)->toBe(1)
        ->and($log->delivery_results['webhook']['failed'] ?? null)->toBe(1);
});

it('rejects a stale second dispatch during the rule cooldown and removes delivery history on deletion', function (): void {
    Queue::fake();
    config()->set('signals.features.alerts.destinations.webhook', [
        'ops' => ['url' => 'https://alerts.example.test/primary'],
        'backup' => ['url' => 'https://alerts.example.test/backup'],
    ]);

    $rule = createAlertDeliveryRule(inlineDestinations: [
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/primary']],
        ['channel' => 'webhook', 'destination' => ['url' => 'https://alerts.example.test/backup']],
    ]);
    $staleRule = SignalAlertRule::query()->findOrFail($rule->id);
    $dispatcher = app(SignalAlertDispatcher::class);

    $log = $dispatcher->dispatch($rule, 2.0);

    expect($log)->not->toBeNull()
        ->and($dispatcher->dispatch($staleRule, 2.0))->toBeNull()
        ->and(SignalAlertLog::query()->where('signal_alert_rule_id', $rule->id)->count())->toBe(1)
        ->and(SignalAlertDelivery::query()->where('signal_alert_log_id', $log->id)->count())->toBe(2);

    expect(app(AlertRuleAdministration::class)->delete($rule->id))->toBeTrue()
        ->and(SignalAlertLog::query()->whereKey($log->id)->exists())->toBeFalse()
        ->and(SignalAlertDelivery::query()->where('signal_alert_log_id', $log->id)->exists())->toBeFalse();
});

it('does not enqueue deliveries when the alert cooldown write is vetoed', function (): void {
    Queue::fake();
    $rule = createAlertDeliveryRule();
    SignalAlertRule::saving(static fn (): bool => false);

    expect(fn () => app(SignalAlertDispatcher::class)->dispatch($rule, 2.0))
        ->toThrow(RuntimeException::class, 'Signal alert cooldown persistence was cancelled.')
        ->and(SignalAlertLog::query()->where('signal_alert_rule_id', $rule->id)->exists())->toBeFalse()
        ->and($rule->fresh()->last_triggered_at)->toBeNull();

    Queue::assertNothingPushed();
});

it('rejects duplicate trusted signature headers before reserving a replay key', function (): void {
    config()->set('signals.ingestion.trusted.secret', 'test-secret');
    $body = '{}';
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret');
    $request = Request::create('/trusted', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    $request->headers->set('X-Signals-Timestamp', [$timestamp, $timestamp]);
    $request->headers->set('X-Signals-Signature', $signature);
    $middleware = app(VerifyTrustedSignalSignature::class);

    expect(fn () => $middleware->handle($request, fn () => response('ok')))
        ->toThrow(HttpException::class, 'Exactly one Signals timestamp and signature are required.');

    $request->headers->set('X-Signals-Timestamp', $timestamp);
    $request->headers->set('X-Signals-Signature', [$signature, $signature]);

    expect(fn () => $middleware->handle($request, fn () => response('ok')))
        ->toThrow(HttpException::class, 'Exactly one Signals timestamp and signature are required.');

    $request->headers->set('X-Signals-Signature', $signature);

    expect($middleware->handle($request, fn () => response('ok'))->getStatusCode())->toBe(200);
});
