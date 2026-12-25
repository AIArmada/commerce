<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

it('clamps inbox chunk size to 256 and processes more than one chunk without lock errors', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Chunk Clamp', 'slug' => 'chunk-clamp', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'chunk-subject', ['analytics'], CarbonImmutable::now()->addDay());
    config()->set('signals.ingestion.batch.chunk_size', 10000);
    config()->set('signals.ingestion.batch.max_worker_limit', 1000);

    $accept = app(AcceptSignalInbox::class);
    $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');

    foreach (range(1, 300) as $index) {
        $accept->accept($property, [
            'event_name' => 'custom.chunk',
            'idempotency_key' => 'chunk-' . $index,
            'consent_token' => $token,
            'occurred_at' => $now->addSeconds($index)->toIso8601String(),
        ], false);
    }

    $chunkInsertSizes = [];
    DB::listen(static function ($query) use (&$chunkInsertSizes): void {
        if (str_contains($query->sql, 'insert into "signal_events"') || str_contains($query->sql, 'INSERT INTO "signal_events"')) {
            $chunkInsertSizes[] = mb_substr_count($query->sql, '), (') + 1;
        }
    });

    $counts = app(ProcessSignalInbox::class)->run(limit: 300);

    expect($counts['processed'])->toBe(300)
        ->and(SignalInbox::query()->where('status', 'pending')->count())->toBe(0)
        ->and(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(300)
        ->and($chunkInsertSizes)->toHaveCount(2)
        ->and(max($chunkInsertSizes))->toBeLessThanOrEqual(256);
});

it('clamps inbox worker limit to max_worker_limit and respects deadlineNs', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Limit Clamp', 'slug' => 'limit-clamp', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'limit-subject', ['analytics'], CarbonImmutable::now()->addDay());
    config()->set('signals.ingestion.batch.max_worker_limit', 20);
    config()->set('signals.ingestion.batch.chunk_size', 16);

    $accept = app(AcceptSignalInbox::class);
    $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');

    foreach (range(1, 25) as $index) {
        $accept->accept($property, [
            'event_name' => 'custom.limit',
            'idempotency_key' => 'limit-' . $index,
            'consent_token' => $token,
            'occurred_at' => $now->addSeconds($index)->toIso8601String(),
        ], false);
    }

    // Already-expired deadline processes 0 chunks
    $expired = app(ProcessSignalInbox::class)->run(limit: 100, deadlineNs: (int) hrtime(true) - 1);
    expect($expired['processed'])->toBe(0)
        ->and(SignalInbox::query()->where('status', 'pending')->count())->toBe(25);

    // Limit 100 clamped to max_worker_limit=20
    $counts = app(ProcessSignalInbox::class)->run(limit: 100);
    expect($counts['processed'])->toBe(20)
        ->and(SignalInbox::query()->where('status', 'pending')->count())->toBe(5);

    // Command drains remaining using config defaults / options
    config()->set('signals.ingestion.batch.worker_limit', 5);
    expect(Artisan::call('signals:process-inbox', ['--chunk' => 16, '--max-seconds' => 0]))->toBe(0);
    expect(SignalInbox::query()->where('status', 'pending')->count())->toBe(0);
});

it('resolves aliased anonymous identifiers via single-parameter ?| query and skips alias probe when identity linkage is hard-disabled', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Alias Query', 'slug' => 'alias-query', 'currency' => 'MYR']);
    $consents = app(ManageSignalConsent::class);
    $links = app(IdentityLinkAdministration::class);
    $expires = CarbonImmutable::now()->addDay();
    $token = $consents->grant($property->id, 'alias-subject', ['analytics', 'identity_linkage'], $expires);

    $identityId = $links->link($property->id, 'alias-subject', $token, 'acct-alias', 'primary-anon');
    $links->link($property->id, 'alias-subject', $token, 'acct-alias', 'alias,with"quote\\slash');

    $accept = app(AcceptSignalInbox::class);
    $accept->accept($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'idempotency_key' => 'alias-hit-1',
        'anonymous_id' => 'alias,with"quote\\slash',
        'consent_token' => $token,
    ], false);

    $aliasQueries = [];
    DB::listen(static function ($query) use (&$aliasQueries): void {
        if (str_contains($query->sql, 'anonymous_aliases')) {
            $aliasQueries[] = $query->sql;
        }
    });

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalEvent::query()->where('idempotency_key', 'alias-hit-1')->sole()->signal_identity_id)->toBe($identityId)
        ->and(SignalIdentity::query()->where('tracked_property_id', $property->id)->count())->toBe(1);

    $probeQueries = array_filter($aliasQueries, static fn (string $sql): bool => str_contains($sql, '?|'));
    expect($probeQueries)->toHaveCount(1);

    // Hard-disable IdentityLinkage -> no alias probe query emitted for that chunk
    config()->set('signals.features.privacy.purposes.identity_linkage', 'disabled');
    $accept->accept($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'idempotency_key' => 'alias-disabled-1',
        'anonymous_id' => 'anon-disabled',
        'consent_token' => $token,
    ], false);

    $disabledQueries = [];
    DB::listen(static function ($query) use (&$disabledQueries): void {
        if (str_contains($query->sql, '?|')) {
            $disabledQueries[] = $query->sql;
        }
    });

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($disabledQueries)->toBe([]);
});

it('skips prior non-heartbeat session probe on heartbeat-only chunks', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Heartbeat Probe', 'slug' => 'heartbeat-probe', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'hb-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');

    // Seed a bounced session with one initial page_view
    $accept->accept($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'idempotency_key' => 'hb-seed',
        'session_identifier' => 'hb-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hb-visitor',
        'consent_token' => $token,
        'occurred_at' => $now->toIso8601String(),
    ], false);
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalSession::query()->where('tracked_property_id', $property->id)->sole()->bounced_at)->not->toBeNull();

    // Queue ONLY a heartbeat event for that bounced session
    $accept->accept($property, [
        'event_name' => 'custom.engagement.active',
        'event_category' => 'engagement',
        'idempotency_key' => 'hb-only-1',
        'session_identifier' => 'hb-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hb-visitor',
        'consent_token' => $token,
        'occurred_at' => $now->addSeconds(5)->toIso8601String(),
    ], false);

    $priorProbeQueries = [];
    DB::listen(static function ($query) use (&$priorProbeQueries): void {
        if (str_contains($query->sql, 'signal_session_id')
            && str_contains($query->sql, 'event_name')
            && str_contains(mb_strtolower($query->sql), 'not in')) {
            $priorProbeQueries[] = $query->sql;
        }
    });

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($priorProbeQueries)->toBe([]);

    // Queue a non-heartbeat event -> MUST probe and un-bounce the session
    $accept->accept($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'idempotency_key' => 'hb-nonhb-1',
        'session_identifier' => 'hb-session',
        'session_started_at' => $now->toIso8601String(),
        'anonymous_id' => 'hb-visitor',
        'consent_token' => $token,
        'occurred_at' => $now->addSeconds(10)->toIso8601String(),
    ], false);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($priorProbeQueries)->toHaveCount(1)
        ->and(SignalSession::query()->where('tracked_property_id', $property->id)->sole()->bounced_at)->toBeNull();
});

it('memoizes property filter config and invalidates immediately when config mutates', function (): void {
    $filter = new SignalPropertyFilter;

    config()->set('signals.features.privacy.properties.allowlist', ['title', 'custom_a']);
    config()->set('signals.features.privacy.properties.extra_blocked_keys', []);
    config()->set('signals.features.privacy.properties.extra_blocked_patterns', []);
    config()->set('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', []);

    expect($filter->filter(['title' => 'Hello', 'custom_a' => 'ok', 'custom_b' => 'drop']))
        ->toBe(['title' => 'Hello', 'custom_a' => 'ok']);

    // Mutate allowlist -> takes effect immediately
    config()->set('signals.features.privacy.properties.allowlist', ['title', 'custom_b']);
    expect($filter->filter(['title' => 'Hello', 'custom_a' => 'drop', 'custom_b' => 'ok']))
        ->toBe(['title' => 'Hello', 'custom_b' => 'ok']);

    // Mutate extra_blocked_patterns -> takes effect immediately
    config()->set('signals.features.privacy.properties.extra_blocked_patterns', ['/custom_b/i']);
    expect($filter->filter(['title' => 'Hello', 'custom_b' => 'blocked']))
        ->toBe(['title' => 'Hello']);

    // Mutate value redaction pattern -> takes effect immediately
    config()->set('signals.features.privacy.properties.value_redaction.extra_blocked_value_patterns', ['/secret-val/i']);
    expect($filter->safeText('secret-val'))->toBeNull()
        ->and($filter->safeText('public-val'))->toBe('public-val');

    // Invalid regex fails closed immediately
    config()->set('signals.features.privacy.properties.extra_blocked_patterns', ['/[invalid/']);
    expect($filter->filter(['title' => 'Hello']))->toBeNull();
});
