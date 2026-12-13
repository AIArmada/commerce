<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

it('durably accepts valid batch members, rejects invalid members, deduplicates and processes without storing credentials', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Batch', 'slug' => 'batch-inbox', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    $event = ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-1', 'consent_token' => $token, 'path' => '/pricing?token=secret', 'properties' => ['title' => 'Pricing', 'password' => 'private']];
    $payload = ['write_key' => $property->write_key, 'events' => [$event, ['event_name' => 'custom.invalid'], [...$event, 'idempotency_key' => 'batch-2', 'consent_token' => str_repeat('b', 64)], $event]];

    $this->postJson('/api/signals/collect/browser-batch', $payload)->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')
        ->assertJsonPath('receipts.1.status', 'rejected')
        ->assertJsonPath('receipts.2.code', 'consent_denied')
        ->assertJsonPath('receipts.3.duplicate', true);

    $row = SignalInbox::query()->sole();
    expect($row->payload)->not->toHaveKey('consent_token')
        ->and($row->payload['path'])->toBe('/pricing')
        ->and($row->payload['properties'])->not->toHaveKey('password')
        ->and(SignalEvent::query()->count())->toBe(0);

    $worker = app(ProcessSignalInbox::class);
    expect($worker->run()['processed'])->toBe(1)
        ->and($worker->run()['processed'])->toBe(0)
        ->and(SignalEvent::query()->count())->toBe(1)
        ->and($row->fresh()->payload)->toBeNull()
        ->and($row->fresh()->status)->toBe('processed');

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$event]])->assertAccepted()
        ->assertJsonPath('receipts.0.receipt_id', $row->id)
        ->assertJsonPath('receipts.0.status', 'processed')
        ->assertJsonPath('receipts.0.duplicate', true);
});

it('scrubs deferred telemetry on withdrawal and deletes receipts during subject erasure', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Batch privacy', 'slug' => 'batch-privacy', 'currency' => 'MYR']);
    $consent = app(ManageSignalConsent::class);
    $token = $consent->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [['event_name' => 'custom.batch', 'idempotency_key' => 'batch-private', 'consent_token' => $token]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $consent->withdraw($property->id, 'subject');
    expect(SignalInbox::query()->sole()->status)->toBe('discarded')
        ->and(SignalInbox::query()->sole()->payload)->toBeNull()
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(0);

    app(ManageSignalSubject::class)->delete($property->id, 'subject');
    expect(SignalInbox::query()->count())->toBe(0)
        ->and(SignalEvent::query()->count())->toBe(0);
});

it('requires signatures for server batches and prevents browser financial events', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Signed batch', 'slug' => 'signed-batch', 'currency' => 'MYR']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    config()->set('signals.ingestion.trusted.secret', 'test-secret');
    $event = ['event_name' => 'order.paid', 'event_category' => 'conversion', 'idempotency_key' => 'server-1', 'transaction_id' => 'payment-1', 'revenue_minor' => 1200, 'currency' => 'MYR', 'consent_token' => $token];
    $payload = ['write_key' => $property->write_key, 'events' => [$event]];

    $this->postJson('/api/signals/collect/server-batch', $payload)->assertUnauthorized();
    $this->postJson('/api/signals/collect/browser-batch', $payload)->assertAccepted()->assertJsonPath('receipts.0.status', 'rejected');
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret');
    $this->call('POST', '/api/signals/collect/server-batch', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp, 'HTTP_X_SIGNALS_SIGNATURE' => $signature], $body)
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalEvent::query()->sole()->revenue_minor)->toBe(1200);
});

it('links host-authorized browser and native installations under one live subject grant without merging unrelated grants', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Cross-platform', 'slug' => 'cross-platform']);
    $other = TrackedProperty::query()->create(['name' => 'Other property', 'slug' => 'cross-platform-other']);
    $consents = app(ManageSignalConsent::class);
    $links = app(IdentityLinkAdministration::class);
    $expires = CarbonImmutable::now()->addDay();
    $token = $consents->grant($property->id, 'subject-a', ['analytics', 'identity_linkage'], $expires);
    $unlinked = $consents->grant($property->id, 'analytics-only', ['analytics'], $expires);

    expect(fn () => $links->link($property->id, 'subject-b', $token, 'account-a', 'browser-a'))->toThrow(SignalConsentDenied::class)
        ->and(fn () => $links->link($other->id, 'subject-a', $token, 'account-a', 'browser-a'))->toThrow(SignalConsentDenied::class)
        ->and(fn () => $links->link($property->id, 'analytics-only', $unlinked, 'account-a', 'browser-a'))->toThrow(SignalConsentDenied::class)
        ->and(SignalIdentity::query()->count())->toBe(0);

    $identity = $links->link($property->id, 'subject-a', $token, 'account-a', 'browser-a');
    expect($links->link($property->id, 'subject-a', $token, 'account-a', 'native-a'))->toBe($identity)
        ->and($links->link($property->id, 'subject-a', $token, 'account-a', 'native-a'))->toBe($identity)
        ->and(fn () => $links->link($property->id, 'subject-a', $token, 'account-b', 'native-a'))->toThrow(SignalConsentDenied::class);

    $otherToken = $consents->grant($property->id, 'subject-b', ['analytics', 'identity_linkage'], $expires);
    $otherIdentity = $links->link($property->id, 'subject-b', $otherToken, 'account-a', 'native-b');
    expect($otherIdentity)->not->toBe($identity)
        ->and($links->link($property->id, 'subject-b', $otherToken, 'account-a', 'native-b'))->toBe($otherIdentity)
        ->and(fn () => $links->link($property->id, 'subject-b', $otherToken, 'account-b', 'native-b'))->toThrow(SignalConsentDenied::class);
    $web = ['event_name' => 'page_view', 'event_category' => 'page_view', 'idempotency_key' => 'cross-platform-web', 'anonymous_id' => 'browser-a', 'session_identifier' => 'web-session', 'path' => '/catalog', 'consent_token' => $token];
    $native = ['event_name' => 'custom.mobile.screen', 'event_category' => 'screen_view', 'idempotency_key' => 'cross-platform-native', 'anonymous_id' => 'native-a', 'session_identifier' => 'native-session', 'consent_token' => $token, 'properties' => ['client_origin' => 'mobile', 'client_platform' => 'android', 'app_version' => '1.0.0', 'app_build' => '42', 'screen' => 'catalog']];

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$web, $native]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')->assertJsonPath('receipts.1.status', 'pending');
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2)
        ->and(SignalEvent::query()->where('signal_identity_id', $identity)->count())->toBe(2)
        ->and(SignalIdentity::query()->findOrFail($identity)->anonymous_aliases)->toBe(['native-a']);

    $peer = [...$native, 'idempotency_key' => 'cross-platform-peer', 'anonymous_id' => 'native-b', 'session_identifier' => 'peer-session', 'consent_token' => $otherToken];
    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$peer]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(SignalEvent::query()->where('signal_identity_id', $otherIdentity)->count())->toBe(1);

    $consents->withdraw($property->id, 'subject-a');
    expect(fn () => $links->link($property->id, 'subject-a', $token, 'account-a', 'native-c'))->toThrow(SignalConsentDenied::class)
        ->and(SignalIdentity::query()->findOrFail($identity)->anonymous_aliases)->toBeNull()
        ->and(SignalIdentity::query()->findOrFail($identity)->external_id)->toBeNull()
        ->and(SignalIdentity::query()->findOrFail($otherIdentity)->external_id)->toBe('account-a');
    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [[...$native, 'idempotency_key' => 'cross-platform-revoked']]])->assertAccepted()
        ->assertJsonPath('receipts.0.code', 'consent_denied');

    $replacement = $consents->grant($property->id, 'subject-a', ['analytics', 'identity_linkage'], $expires);
    $replacementIdentity = $links->link($property->id, 'subject-a', $replacement, 'account-a', 'native-a');
    expect($replacementIdentity)->not->toBe($identity)
        ->and(SignalEvent::query()->where('signal_identity_id', $identity)->count())->toBe(2)
        ->and(SignalEvent::query()->where('signal_identity_id', $replacementIdentity)->count())->toBe(0)
        ->and(SignalEvent::query()->where('signal_identity_id', $otherIdentity)->count())->toBe(1);
});

it('discards a deferred cross-grant account claim without changing an existing anonymous identity or its peers', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Deferred identity', 'slug' => 'deferred-identity']);
    $consents = app(ManageSignalConsent::class);
    $expires = CarbonImmutable::now()->addDay();
    $first = $consents->grant($property->id, 'first', ['analytics', 'identity_linkage'], $expires);
    $second = $consents->grant($property->id, 'second', ['analytics', 'identity_linkage'], $expires);
    $identity = app(IdentityLinkAdministration::class)->link($property->id, 'first', $first, 'account-a', 'first-device');
    $anonymous = ['event_name' => 'custom.batch', 'idempotency_key' => 'anonymous-second', 'consent_token' => $second, 'anonymous_id' => 'second-device'];

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$anonymous]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);
    $secondIdentity = SignalIdentity::query()->where('anonymous_id', 'second-device')->sole();

    config()->set('signals.ingestion.trusted.secret', 'test-secret');
    $outcome = [...$anonymous, 'event_name' => 'order.paid', 'event_category' => 'conversion', 'revenue_minor' => 1200, 'currency' => 'MYR'];
    $conflict = [...$outcome, 'idempotency_key' => 'conflicting-account', 'transaction_id' => 'conflicting-payment', 'external_id' => 'account-a'];
    $valid = [...$outcome, 'idempotency_key' => 'valid-account', 'transaction_id' => 'valid-payment', 'external_id' => 'account-b'];
    $body = json_encode(['write_key' => $property->write_key, 'events' => [$conflict, $valid]], JSON_THROW_ON_ERROR);
    $timestamp = (string) time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $body, 'test-secret');

    $this->call('POST', '/api/signals/collect/server-batch', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNALS_TIMESTAMP' => $timestamp, 'HTTP_X_SIGNALS_SIGNATURE' => $signature], $body)
        ->assertAccepted()->assertJsonPath('receipts.0.status', 'pending')->assertJsonPath('receipts.1.status', 'pending');

    $counts = app(ProcessSignalInbox::class)->run();
    expect($counts['discarded'])->toBe(1)
        ->and($counts['processed'])->toBe(1)
        ->and(SignalInbox::query()->where('idempotency_key', 'conflicting-account')->sole()->failure_code)->toBe('consent_unavailable')
        ->and(SignalIdentity::query()->findOrFail($identity)->external_id)->toBe('account-a')
        ->and($secondIdentity->fresh()->external_id)->toBe('account-b')
        ->and(SignalIdentity::query()->count())->toBe(2)
        ->and(SignalEvent::query()->where('idempotency_key', 'conflicting-account')->count())->toBe(0);
});

it('does not inherit marketing attribution from a preceding deferred event without a shared session', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Batch attribution', 'slug' => 'batch-attribution']);
    $consents = app(ManageSignalConsent::class);
    $expires = CarbonImmutable::now()->addDay();
    $first = $consents->grant($property->id, 'first', ['analytics', 'marketing'], $expires);
    $second = $consents->grant($property->id, 'second', ['analytics', 'marketing'], $expires);
    $withSession = ['event_name' => 'custom.batch', 'idempotency_key' => 'with-session', 'consent_token' => $first, 'session_identifier' => 'first-session', 'utm_source' => 'first-source'];
    $withoutSession = ['event_name' => 'custom.batch', 'idempotency_key' => 'without-session', 'consent_token' => $second];

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$withSession, $withoutSession]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')->assertJsonPath('receipts.1.status', 'pending');
    SignalInbox::query()->where('idempotency_key', 'with-session')->update(['available_at' => CarbonImmutable::now()->subMinute()]);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2)
        ->and(SignalEvent::query()->where('idempotency_key', 'with-session')->sole()->source)->toBe('first-source')
        ->and(SignalEvent::query()->where('idempotency_key', 'without-session')->sole()->source)->toBeNull()
        ->and(SignalEvent::query()->where('idempotency_key', 'without-session')->sole()->signal_session_id)->toBeNull();
});

it('discards a conflicting session observation before creating or updating its identity', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Session conflict', 'slug' => 'session-conflict']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $first = ['event_name' => 'custom.batch', 'idempotency_key' => 'first', 'consent_token' => $token, 'anonymous_id' => 'original', 'session_identifier' => 'shared-session'];

    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$first]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);

    $conflict = [...$first, 'idempotency_key' => 'conflict', 'anonymous_id' => 'different', 'external_id' => 'unwanted-account'];
    $valid = [...$first, 'idempotency_key' => 'valid'];
    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => [$conflict, $valid]])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending')->assertJsonPath('receipts.1.status', 'pending');

    $counts = app(ProcessSignalInbox::class)->run();
    expect($counts['discarded'])->toBe(1)
        ->and($counts['processed'])->toBe(1)
        ->and(SignalIdentity::query()->sole()->anonymous_id)->toBe('original')
        ->and(SignalIdentity::query()->sole()->external_id)->toBeNull()
        ->and(SignalEvent::query()->count())->toBe(2)
        ->and(SignalInbox::query()->where('idempotency_key', 'conflict')->sole()->failure_code)->toBe('consent_unavailable');
});

it('merges an already observed anonymous installation only through a trusted same-grant link and reconciles projections', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Merge property', 'slug' => 'merge-property', 'timezone' => 'UTC']);
    $consents = app(ManageSignalConsent::class);
    $links = app(IdentityLinkAdministration::class);
    $token = $consents->grant($property->id, 'merge-subject', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $account = $links->link($property->id, 'merge-subject', $token, 'merge-account', 'merge-web');

    $events = [
        ['event_name' => 'page_view', 'event_category' => 'page_view', 'idempotency_key' => 'merge-web-event', 'anonymous_id' => 'merge-web', 'session_identifier' => 'merge-web-session', 'consent_token' => $token],
        ['event_name' => 'page_view', 'event_category' => 'page_view', 'idempotency_key' => 'merge-native-event', 'anonymous_id' => 'merge-native', 'session_identifier' => 'merge-native-session', 'consent_token' => $token],
    ];
    $this->postJson('/api/signals/collect/browser-batch', ['write_key' => $property->write_key, 'events' => $events])->assertAccepted();
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);
    $projection = app(ProcessSignalProjections::class);
    $projection->run();

    $anonymous = SignalIdentity::query()->where('anonymous_id', 'merge-native')->sole();
    $eventIds = SignalEvent::query()->orderBy('id')->pluck('id')->all();
    $sessionIds = SignalSession::query()->orderBy('id')->pluck('id')->all();
    expect(SignalDailyMetric::query()->sole()->unique_visitors)->toBe(2);

    expect(fn () => app(IdentifySignalIdentity::class)->handle($property, ['anonymous_id' => 'merge-native', 'external_id' => 'merge-account', 'consent_token' => $token]))->toThrow(SignalConsentDenied::class)
        ->and(SignalIdentity::query()->count())->toBe(2);

    expect(fn () => DB::transaction(function () use ($links, $property, $token, $account): void {
        expect($links->link($property->id, 'merge-subject', $token, 'merge-account', 'merge-native'))->toBe($account);
        expect(SignalIdentity::query()->count())->toBe(1);

        throw new RuntimeException('rollback identity merge');
    }))->toThrow(RuntimeException::class, 'rollback identity merge');
    expect(SignalIdentity::query()->count())->toBe(2)
        ->and(SignalEvent::query()->where('signal_identity_id', $anonymous->id)->count())->toBe(1);

    expect($links->link($property->id, 'merge-subject', $token, 'merge-account', 'merge-native'))->toBe($account)
        ->and($links->link($property->id, 'merge-subject', $token, 'merge-account', 'merge-native'))->toBe($account)
        ->and(SignalIdentity::query()->count())->toBe(1)
        ->and(SignalIdentity::query()->findOrFail($account)->anonymous_aliases)->toBe(['merge-native'])
        ->and(SignalEvent::query()->where('signal_identity_id', $account)->count())->toBe(2)
        ->and(SignalSession::query()->where('signal_identity_id', $account)->count())->toBe(2)
        ->and(SignalEvent::query()->orderBy('id')->pluck('id')->all())->toBe($eventIds)
        ->and(SignalSession::query()->orderBy('id')->pluck('id')->all())->toBe($sessionIds);

    $projection->run();
    $metric = SignalDailyMetric::query()->sole();
    expect($metric->unique_visitors)->toBe(1)
        ->and($metric->events)->toBe(2)
        ->and($metric->sessions)->toBe(2);

    $other = $links->link($property->id, 'merge-subject', $token, 'other-account', 'other-device');
    expect(fn () => $links->link($property->id, 'merge-subject', $token, 'merge-account', 'other-device'))->toThrow(SignalConsentDenied::class)
        ->and(SignalIdentity::query()->findOrFail($other)->external_id)->toBe('other-account');
});

it('refuses trusted merge alias overflow without moving the original identity or its observations', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Bounded merge', 'slug' => 'bounded-merge']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'bounded-subject', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $links = app(IdentityLinkAdministration::class);
    $account = $links->link($property->id, 'bounded-subject', $token, 'bounded-account', 'first-installation');

    $aliases = array_map(static fn (int $index): string => 'alias-' . $index, range(1, 32));
    SignalIdentity::query()->findOrFail($account)->update(['anonymous_aliases' => $aliases]);

    $anonymous = app(IdentifySignalIdentity::class)->handle($property, ['anonymous_id' => 'excess-device', 'consent_token' => $token]);
    expect(fn () => $links->link($property->id, 'bounded-subject', $token, 'bounded-account', 'excess-device'))->toThrow(SignalConsentDenied::class)
        ->and(SignalIdentity::query()->count())->toBe(2)
        ->and(SignalIdentity::query()->findOrFail($account)->anonymous_aliases)->toBe($aliases)
        ->and($anonymous->fresh()->external_id)->toBeNull();
});

it('rolls back the entire explicit merge when saving the surviving identity is cancelled', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Cancelled merge', 'slug' => 'cancelled-merge']);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'cancelled-subject', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $links = app(IdentityLinkAdministration::class);
    $account = $links->link($property->id, 'cancelled-subject', $token, 'cancelled-account', 'first-device');
    $anonymous = app(IdentifySignalIdentity::class)->handle($property, ['anonymous_id' => 'second-device', 'consent_token' => $token]);

    SignalIdentity::saving(static fn (SignalIdentity $identity): bool => $identity->id !== $account || ! $identity->isDirty('anonymous_aliases'));

    expect(fn () => $links->link($property->id, 'cancelled-subject', $token, 'cancelled-account', 'second-device'))
        ->toThrow(RuntimeException::class, 'Merged identity persistence was cancelled.')
        ->and(SignalIdentity::query()->count())->toBe(2)
        ->and(SignalIdentity::query()->findOrFail($account)->anonymous_aliases)->toBeNull()
        ->and(SignalIdentity::query()->findOrFail($anonymous->id)->external_id)->toBeNull();
});
