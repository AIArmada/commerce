<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Orders\Events\OrderPaymentRecorded;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Contracts\UserAgentParser;
use AIArmada\Signals\Drivers\MatomoUserAgentParser;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ResolveSession;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(SignalsTestCase::class);

function wave3TrackedProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Wave3 ' . $slug,
        'slug' => $slug,
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);
}

function wave3Grant(TrackedProperty $property, string $subject): string
{
    return app(ManageSignalConsent::class)->grant(
        $property->id,
        $subject,
        ManageSignalConsent::PURPOSES,
        CarbonImmutable::now()->addDay(),
    );
}

/**
 * @param  list<string>  $keys
 * @return list<array<string, mixed>>
 */
function wave3Payloads(string $token, string $anonymousId, array $keys, array $extra = []): array
{
    return array_map(static fn (string $key): array => array_merge([
        'event_name' => 'custom.wave3',
        'idempotency_key' => $key,
        'consent_token' => $token,
        'anonymous_id' => $anonymousId,
        'occurred_at' => CarbonImmutable::now()->toIso8601String(),
    ], $extra), $keys);
}

it('processes every property fairly instead of starving newer properties behind a backlogged one', function (): void {
    $propertyA = wave3TrackedProperty('wave3-fair-a');
    $propertyB = wave3TrackedProperty('wave3-fair-b');
    $tokenA = wave3Grant($propertyA, 'wave3-fair-subject-a');
    $tokenB = wave3Grant($propertyB, 'wave3-fair-subject-b');
    $accept = app(AcceptSignalInbox::class);

    $keysA = array_map(static fn (int $index): string => 'wave3-fair-a-' . $index, range(1, 200));
    $keysB = array_map(static fn (int $index): string => 'wave3-fair-b-' . $index, range(1, 10));

    foreach (array_chunk($keysA, 100) as $chunk) {
        $accept->acceptBatch($propertyA, wave3Payloads($tokenA, 'wave3-fair-visitor-a', $chunk), false);
    }

    $accept->acceptBatch($propertyB, wave3Payloads($tokenB, 'wave3-fair-visitor-b', $keysB), false);

    SignalInbox::query()->where('tracked_property_id', $propertyA->id)
        ->update(['available_at' => CarbonImmutable::now()->subMinutes(10)]);
    SignalInbox::query()->where('tracked_property_id', $propertyB->id)
        ->update(['available_at' => CarbonImmutable::now()->subMinutes(9)]);

    $counts = app(ProcessSignalInbox::class)->run(100);

    expect($counts['processed'])->toBe(100)
        ->and(SignalInbox::query()->where('tracked_property_id', $propertyB->id)->where('status', 'processed')->count())->toBe(10)
        ->and(SignalInbox::query()->where('tracked_property_id', $propertyA->id)->where('status', 'processed')->count())->toBe(90)
        ->and(SignalInbox::query()->where('tracked_property_id', $propertyA->id)->where('status', 'pending')->count())->toBe(110);
});

it('rolls back the accepted inbox receipt atomically with the outer commerce transaction', function (): void {
    $owner = User::query()->firstOrFail();
    $property = wave3TrackedProperty('wave3-rollback');
    $token = wave3Grant($property, 'wave3-rollback-subject');
    $accept = app(AcceptSignalInbox::class);

    try {
        DB::transaction(function () use ($accept, $property, $token): void {
            $receipt = $accept->accept($property, wave3Payloads($token, 'wave3-rollback-visitor', ['wave3-rollback-1'])[0], false);

            expect($receipt['status'])->toBe('pending')
                ->and(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1);

            throw new RuntimeException('wave3 rollback probe');
        });

        $this->fail('The outer transaction should have rolled back.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('wave3 rollback probe');
    }

    expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

    $order = new Order;
    $order->forceFill([
        'grand_total' => 5000,
        'paid_at' => now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    $dispatchProperty = wave3TrackedProperty('wave3-rollback-dispatch');
    wave3Grant($dispatchProperty, 'wave3-rollback-dispatch-subject');

    try {
        DB::transaction(function () use ($order): void {
            Event::dispatch(new OrderPaymentRecorded($order, 'txn-wave3-rollback', 'stripe', 5000, now()->toIso8601String()));

            throw new RuntimeException('wave3 dispatch rollback probe');
        });

        $this->fail('The dispatch transaction should have rolled back.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('wave3 dispatch rollback probe');
    }

    expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $dispatchProperty->id)->count())->toBe(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $dispatchProperty->id)->count())->toBe(0);
});

it('discards the receipt without projecting an event when consent is withdrawn before processing', function (): void {
    $property = wave3TrackedProperty('wave3-consent-precedence');
    $token = wave3Grant($property, 'wave3-precedence-subject');

    $receipt = app(AcceptSignalInbox::class)->accept(
        $property,
        wave3Payloads($token, 'wave3-precedence-visitor', ['wave3-precedence-1'])[0],
        false,
    );

    expect($receipt['status'])->toBe('pending');

    app(ManageSignalConsent::class)->withdraw($property->id, 'wave3-precedence-subject');

    app(ProcessSignalInbox::class)->run();

    $row = SignalInbox::query()->withoutOwnerScope()->findOrFail($receipt['receipt_id']);

    expect($row->status)->toBe('discarded')
        ->and($row->failure_code)->toBe('consent_changed')
        ->and($row->event_id)->toBeNull()
        ->and(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(0);
});

it('produces exactly one receipt and one event for duplicate commerce dispatch', function (): void {
    $owner = User::query()->firstOrFail();
    $property = wave3TrackedProperty('wave3-duplicate');
    wave3Grant($property, 'wave3-duplicate-subject');

    $order = new Order;
    $order->forceFill([
        'grand_total' => 7000,
        'paid_at' => now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    Event::dispatch(new OrderPaymentRecorded($order, 'txn-wave3-duplicate', 'stripe', 7000, now()->toIso8601String()));
    Event::dispatch(new OrderPaymentRecorded($order, 'txn-wave3-duplicate', 'stripe', 7000, now()->toIso8601String()));

    expect(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(1);

    app(ProcessSignalInbox::class)->run();
    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(1);
});

it('binds the user agent parser as a singleton and caches parsed results', function (): void {
    $parser = app(UserAgentParser::class);

    expect($parser)->toBeInstanceOf(MatomoUserAgentParser::class)
        ->and(app(UserAgentParser::class))->toBe($parser);

    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    $first = $parser->parse($userAgent);
    $second = $parser->parse($userAgent);

    expect($second)->toBe($first)
        ->and(Cache::store()->has('signals:ua:' . hash('sha256', mb_substr($userAgent, 0, 1024))))->toBeTrue()
        ->and($parser->parse(''))->toMatchArray([
            'device_type' => null,
            'browser' => null,
            'os' => null,
            'is_bot' => false,
        ]);

    config()->set('signals.features.ua_parsing.enabled', false);

    expect($parser->parse($userAgent)['browser'])->toBeNull();
});

it('keeps the first bot identification timestamp stable across repeat bot events', function (): void {
    $property = wave3TrackedProperty('wave3-bot');
    $token = wave3Grant($property, 'wave3-bot-subject');
    $resolveSession = app(ResolveSession::class);
    $payload = [
        'consent_token' => $token,
        'session_identifier' => 'wave3-bot-session',
        'session_started_at' => CarbonImmutable::now()->toIso8601String(),
        'occurred_at' => CarbonImmutable::now()->toIso8601String(),
        'is_bot' => true,
    ];

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01T10:00:00Z'));
    $first = $resolveSession->handle($property, null, $payload);
    $firstIdentifiedAt = $first->identified_as_bot_at;

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01T11:00:00Z'));
    $second = $resolveSession->handle($property, null, $payload);
    CarbonImmutable::setTestNow();

    expect($firstIdentifiedAt)->not->toBeNull()
        ->and($second->id)->toBe($first->id)
        ->and(SignalSession::query()->withoutOwnerScope()->findOrFail($second->id)->identified_as_bot_at?->equalTo($firstIdentifiedAt))->toBeTrue();
});

it('uses the recalibrated ingestion rate limit defaults', function (): void {
    expect(config('signals.ingestion.browser.actor_rate_limit_per_minute'))->toBe(240)
        ->and(config('signals.ingestion.browser.ip_ceiling_per_minute'))->toBe(15000)
        ->and(config('signals.ingestion.browser.property_rate_limit_per_minute'))->toBe(30000)
        ->and(config('signals.ingestion.trusted.rate_limit_per_minute'))->toBe(60000)
        ->and(config('signals.ingestion.trusted.property_rate_limit_per_minute'))->toBe(60000);
});
