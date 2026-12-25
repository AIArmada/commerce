<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Ingestion\Support\VerifiedSignalContexts;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

function consentProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

it('rejects absent, forged, expired, withdrawn and cross-property consent tokens', function (): void {
    $property = consentProperty('consent-primary');
    $other = consentProperty('consent-other');
    $action = app(IngestSignalEvent::class);
    $manage = app(ManageSignalConsent::class);
    $payload = ['event_name' => 'custom.consent', 'session_identifier' => 'consent-session'];

    expect(fn () => $action->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);
    expect(fn () => $action->handle($property, $payload + ['consent_token' => str_repeat('a', 64)], true))->toThrow(SignalConsentDenied::class);

    $token = $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    $payload['consent_token'] = $token;
    expect($action->handle($property, $payload, false)->consent_id)->not->toBeNull();
    expect(fn () => $action->handle($other, $payload, false))->toThrow(SignalConsentDenied::class);

    $manage->withdraw($property->id, 'subject-a');
    expect(fn () => $action->handle($property, $payload, true))->toThrow(SignalConsentDenied::class);

    $payload['consent_token'] = $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    $manage->expire($property->id, 'subject-a');
    expect(fn () => $action->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);

    $manage->reject($property->id, 'subject-a');
    expect(fn () => $action->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);
    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(1);
});

it('keeps analytics-only consent anonymous and excludes marketing attribution', function (): void {
    $property = consentProperty('consent-purposes');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject-b', ['analytics'], CarbonImmutable::now()->addDay());
    $event = app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'custom.purpose',
        'consent_token' => $token,
        'external_id' => 'private-user',
        'anonymous_id' => 'opaque-visitor',
        'email' => 'private@example.test',
        'utm_source' => 'campaign',
        'referrer' => 'https://example.test/private?secret=1',
        'path' => '/pricing?secret=2',
        'url' => 'https://example.test/pricing?token=3#private',
        'session_identifier' => 'opaque-session',
    ], true);

    $identity = $property->identities()->firstOrFail();
    expect($identity->external_id)->toBeNull()
        ->and($identity->email)->toBeNull()
        ->and($event->source)->toBeNull()
        ->and($event->referrer)->toBeNull()
        ->and($event->path)->toBe('/pricing')
        ->and($event->url)->toBe('https://example.test/pricing');
});

it('exports only the requested subject and permanently removes its raw telemetry and token', function (): void {
    $property = consentProperty('consent-erasure');
    $manage = app(ManageSignalConsent::class);
    $subjects = app(ManageSignalSubject::class);
    $ingest = app(IngestSignalEvent::class);
    $token = $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    $other = $manage->grant($property->id, 'subject-b', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.erase', 'session_identifier' => 'session-a', 'anonymous_id' => 'anon-a', 'consent_token' => $token];
    $ingest->handle($property, $payload, false);
    $ingest->handle($property, ['event_name' => 'custom.other', 'consent_token' => $other], false);

    expect($subjects->export($property->id, 'subject-a', 'events')['records'])->toHaveCount(1);
    expect(app(ProcessSignalProjections::class)->run()['processed'])->toBe(2);

    $subjects->delete($property->id, 'subject-a');
    expect($subjects->export($property->id, 'subject-a', 'events')['records'])->toBeEmpty()
        ->and($property->sessions()->count())->toBe(0)
        ->and($property->identities()->count())->toBe(0)
        ->and($property->events()->count())->toBe(1);
    expect(app(ProcessSignalProjections::class)->run()['processed'])->toBeGreaterThan(0);
    expect(fn () => $ingest->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);

    $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    expect(fn () => $ingest->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);
});

it('prunes bounded expired raw events repeatably without touching recent records', function (): void {
    $property = consentProperty('consent-prune');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    $ingest = app(IngestSignalEvent::class);
    $payload = ['event_name' => 'custom.prune', 'consent_token' => $token];

    $ingest->handle($property, $payload + ['occurred_at' => CarbonImmutable::now()->subDays(100)->toIso8601String()], false);
    $ingest->handle($property, $payload + ['occurred_at' => CarbonImmutable::now()->subDays(101)->toIso8601String()], false);
    $ingest->handle($property, $payload, false);

    $prune = app(PruneSignalTelemetry::class);
    expect($prune->run(1))->toBe(0);
    app(ProcessSignalProjections::class)->run();
    expect($prune->run(1))->toBe(1)
        ->and($prune->run(1))->toBe(1)
        ->and($prune->run(1))->toBe(0)
        ->and($property->events()->count())->toBe(1);
});

it('does not permit a second owner to export or withdraw another owners subject', function (): void {
    $property = consentProperty('consent-owner');
    $manage = app(ManageSignalConsent::class);
    $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());
    $other = User::query()->create(['name' => 'Other', 'email' => 'other-consent@example.test', 'password' => 'secret']);

    OwnerContext::withOwner($other, function () use ($property, $manage): void {
        expect(fn () => $manage->withdraw($property->id, 'subject-a'))->toThrow(AuthorizationException::class);
        expect(fn () => app(ManageSignalSubject::class)->export($property->id, 'subject-a', 'events'))->toThrow(AuthorizationException::class);
    });
});

it('denies public collection without a grant and accepts only the live token', function (): void {
    $property = consentProperty('consent-http');
    $payload = ['write_key' => $property->write_key, 'event_name' => 'custom.consent-http'];
    $this->postJson('/api/signals/collect/browser-event', $payload)->assertForbidden();

    $manage = app(ManageSignalConsent::class);
    $token = $manage->grant($property->id, 'http-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $this->postJson('/api/signals/collect/browser-event', $payload + ['consent_token' => $token])->assertAccepted();
    $manage->withdraw($property->id, 'http-subject');
    $this->postJson('/api/signals/collect/browser-event', $payload + ['consent_token' => $token])->assertForbidden();

    expect($property->events()->count())->toBe(1);
});

it('rejects a queued browser revision after the host regrants consent', function (): void {
    $property = consentProperty('consent-browser-revision');
    $manage = app(ManageSignalConsent::class);
    $old = $manage->grant($property->id, 'browser-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $revision = hash('sha256', 'signals-browser-revision:' . hash('sha256', $old));
    $manage->withdraw($property->id, 'browser-subject');
    $new = $manage->grant($property->id, 'browser-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['write_key' => $property->write_key, 'event_name' => 'custom.revision', 'consent_token' => $new];

    $this->postJson('/api/signals/collect/browser-event', $payload + ['consent_revision' => $revision])->assertForbidden();
    $this->postJson('/api/signals/collect/browser-event', $payload + ['consent_revision' => hash('sha256', 'signals-browser-revision:' . hash('sha256', $new))])->assertAccepted();
    expect($property->events()->count())->toBe(1);
});

it('removes previously collected identity linkage and attribution when consent is narrowed', function (): void {
    $property = consentProperty('consent-downgrade');
    $manage = app(ManageSignalConsent::class);
    $token = $manage->grant($property->id, 'subject', ['analytics', 'identity_linkage', 'marketing'], CarbonImmutable::now()->addDay());
    $ingest = app(IngestSignalEvent::class);
    $payload = ['event_name' => 'custom.downgrade', 'external_id' => 'customer-1', 'anonymous_id' => 'visitor-1', 'session_identifier' => 'session-1', 'utm_source' => 'campaign', 'email' => 'private@example.test'];
    $before = $ingest->handle($property, $payload + ['consent_token' => $token], true);
    expect($before->source)->toBe('campaign')
        ->and($property->identities()->firstOrFail()->external_id)->toBe('customer-1');

    $ingest->handle($property, array_replace($payload, ['anonymous_id' => 'visitor-2', 'session_identifier' => 'session-2', 'consent_token' => $token]), true);
    expect($property->identities()->firstOrFail()->anonymous_aliases)->toBe(['visitor-2']);

    $new = $manage->grant($property->id, 'subject', ['analytics'], CarbonImmutable::now()->addDay());
    expect($before->fresh()->source)->toBeNull()
        ->and($property->identities()->firstOrFail()->email)->toBeNull()
        ->and($property->identities()->firstOrFail()->external_id)->toBeNull()
        ->and($property->identities()->firstOrFail()->anonymous_aliases)->toBeNull()
        ->and($property->sessions()->firstOrFail()->utm_source)->toBeNull();

    $after = $ingest->handle($property, $payload + ['consent_token' => $new], true);
    expect($after->source)->toBeNull()
        ->and($property->identities()->firstOrFail()->external_id)->toBeNull();
});

it('requires experience consent and scrubs spatial observations on withdrawal, narrowing and expiry', function (): void {
    $property = consentProperty('experience-consent');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/catalog',
        'page_version' => 'v1',
    ]]);

    $payload = function (string $viewId): array {
        return [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/catalog',
            'properties' => [
                'page_version' => 'v1',
                'viewport_bucket' => 'desktop',
                'viewport_width' => 1200,
                'viewport_height' => 800,
                'document_width' => 1200,
                'document_height' => 3000,
                'scroll_x' => 0,
                'scroll_y' => 600,
                'x_bp' => 2500,
                'y_bp' => 2667,
                'view_id' => $viewId,
                'rage' => false,
                'dead' => false,
            ],
        ];
    };

    $analyticsOnly = $manage->grant($property->id, 'subject-0', ['analytics'], CarbonImmutable::now()->addDay());
    $firstPayload = $payload((string) Str::uuid());

    expect(fn () => $ingest->handle($property, $firstPayload + ['consent_token' => $analyticsOnly], false))->toThrow(SignalConsentDenied::class)
        ->and(fn () => $accept->accept($property, $firstPayload + ['consent_token' => $analyticsOnly, 'idempotency_key' => 'blocked'], false))->toThrow(SignalConsentDenied::class);

    $events = [];

    for ($i = 1; $i <= 5; $i++) {
        $grant = $manage->grant($property->id, 'subject-' . $i, ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
        $event = $ingest->handle($property, $payload((string) Str::uuid()) + ['consent_token' => $grant], false);
        $events[$i] = $event;

        expect($event->signal_identity_id)->toBeNull()
            ->and($event->signal_session_id)->toBeNull()
            ->and($event->active_duration_milliseconds)->toBe(0)
            ->and($event->event_category)->toBe('engagement')
            ->and($event->properties)->toMatchArray([
                'page_version' => 'v1',
                'viewport_bucket' => 'desktop',
                'rage' => false,
                'dead' => false,
            ]);
    }

    expect($property->identities()->count())->toBe(0)
        ->and($property->sessions()->count())->toBe(0);

    $manage->grant($property->id, 'subject-4', ['analytics'], CarbonImmutable::now()->addDay());
    $manage->withdraw($property->id, 'subject-5');
    SignalConsent::query()->whereKey($events[3]->consent_id)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    app(PruneSignalTelemetry::class)->run();

    expect($events[4]->fresh()->properties)->toBeNull()
        ->and($events[5]->fresh()->properties)->toBeNull()
        ->and($events[3]->fresh()->properties)->toBeNull()
        ->and($events[1]->fresh()->properties)->not->toBeNull();
});

it('scrubs spatial observations when an expired grant is renewed with experience recording before pruning', function (): void {
    $property = consentProperty('experience-renewal');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/catalog',
        'page_version' => 'v1',
    ]]);

    $payload = function (): array {
        return [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/catalog',
            'properties' => [
                'page_version' => 'v1',
                'viewport_bucket' => 'desktop',
                'viewport_width' => 1200,
                'viewport_height' => 800,
                'document_width' => 1200,
                'document_height' => 3000,
                'scroll_x' => 0,
                'scroll_y' => 600,
                'x_bp' => 2500,
                'y_bp' => 2667,
                'view_id' => (string) Str::uuid(),
                'rage' => false,
                'dead' => false,
            ],
        ];
    };

    $liveToken = $manage->grant($property->id, 'live-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $liveEvent = $ingest->handle($property, $payload() + ['consent_token' => $liveToken], false);
    $manage->grant($property->id, 'live-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    expect($liveEvent->fresh()->properties)->not->toBeNull();

    $expiredToken = $manage->grant($property->id, 'expired-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $expiredEvent = $ingest->handle($property, $payload() + ['consent_token' => $expiredToken], false);
    expect($expiredEvent->fresh()->properties)->not->toBeNull();

    SignalConsent::query()->whereKey($expiredEvent->consent_id)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    $manage->grant($property->id, 'expired-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    expect($expiredEvent->fresh()->properties)->toBeNull()
        ->and($expiredEvent->fresh()->property_types)->toBeNull();

    $withdrawnToken = $manage->grant($property->id, 'withdrawn-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    $withdrawnEvent = $ingest->handle($property, $payload() + ['consent_token' => $withdrawnToken], false);
    $manage->withdraw($property->id, 'withdrawn-subject');
    $manage->grant($property->id, 'withdrawn-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());
    expect($withdrawnEvent->fresh()->properties)->toBeNull();
});

it('scrubs historical declared and nested marketing properties after catalog changes without touching another subject', function (): void {
    $property = consentProperty('consent-property-provenance');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $name = 'custom.provenance';
    $definitions = config('signals.ingestion.event_definitions');
    $definitions[$name] = [
        'producer' => 'test', 'sources' => ['trusted'],
        'properties' => ['offer_label' => ['type' => 'string', 'sensitivity' => 'marketing']],
    ];
    config()->set('signals.ingestion.event_definitions', $definitions);
    $token = $manage->grant($property->id, 'subject-a', ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
    $otherToken = $manage->grant($property->id, 'subject-b', ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => $name, 'properties' => ['offer_label' => 'spring', 'details' => ['campaign' => 'private', 'duration' => 12]]];
    $direct = $ingest->handle($property, $payload + ['consent_token' => $token], true);
    $other = $ingest->handle($property, $payload + ['consent_token' => $otherToken], true);
    expect($direct->marketing_property_keys)->toBe(['offer_label'])
        ->and($accept->accept($property, $payload + ['consent_token' => $token, 'idempotency_key' => 'provenance-deferred'], true)['status'])->toBe('pending');

    unset($definitions[$name]['properties']['offer_label']);
    config()->set('signals.ingestion.event_definitions', $definitions);
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);
    $deferred = $property->events()->where('idempotency_key', 'provenance-deferred')->sole();
    expect($deferred->marketing_property_keys)->toBe(['offer_label']);

    $manage->grant($property->id, 'subject-a', ['analytics'], CarbonImmutable::now()->addDay());

    foreach ([$direct, $deferred] as $event) {
        expect($event->fresh()->properties)->toBe(['details' => ['duration' => 12]])
            ->and($event->fresh()->property_types)->toBe(['details' => ['duration' => 'number']])
            ->and($event->fresh()->marketing_property_keys)->toBeNull();
    }

    expect($other->fresh()->properties)->toEqual($payload['properties'])
        ->and($other->fresh()->marketing_property_keys)->toBe(['offer_label'])
        ->and($property->events()->count())->toBe(3);
});

it('scrubs marketing traits independently of identity linkage and prevents reintroduction through direct or deferred collection', function (): void {
    config()->set('signals.features.privacy.property_allowlist', ['*']);
    $property = consentProperty('consent-marketing-traits');
    $manage = app(ManageSignalConsent::class);
    $identify = app(IdentifySignalIdentity::class);
    $token = $manage->grant($property->id, 'subject-a', ['analytics', 'identity_linkage', 'marketing'], CarbonImmutable::now()->addDay());
    $otherToken = $manage->grant($property->id, 'subject-b', ['analytics', 'identity_linkage', 'marketing'], CarbonImmutable::now()->addDay());
    $traits = ['plan' => 'pro', 'details' => ['campaign' => 'spring', 'tier' => 2]];
    $identity = $identify->handle($property, ['anonymous_id' => 'a', 'external_id' => 'account-a', 'traits' => $traits, 'consent_token' => $token]);
    $other = $identify->handle($property, ['anonymous_id' => 'b', 'traits' => $traits, 'consent_token' => $otherToken]);
    expect($identity->traits)->toEqual($traits);
    $new = $manage->grant($property->id, 'subject-a', ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
    $expected = ['plan' => 'pro', 'details' => ['tier' => 2]];
    expect($identity->fresh()->traits)->toEqual($expected)
        ->and($identity->fresh()->external_id)->toBe('account-a')
        ->and($other->fresh()->traits)->toEqual($traits);

    $identify->handle($property, ['anonymous_id' => 'a', 'traits' => $traits, 'consent_token' => $new]);
    expect($identity->fresh()->traits)->toEqual($expected);

    $receipt = app(AcceptSignalInbox::class)->accept($property, ['event_name' => 'custom.traits', 'anonymous_id' => 'a', 'traits' => $traits, 'consent_token' => $new, 'idempotency_key' => 'marketing-traits'], true);
    expect($receipt['status'])->toBe('pending');
    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($identity->fresh()->traits)->toEqual($expected);
});

it('binds a locked ingestion context to the transaction, property and original grant', function (): void {
    $property = consentProperty('context-property');
    $other = consentProperty('context-other');
    $manage = app(ManageSignalConsent::class);
    $first = $manage->grant($property->id, 'first', ['analytics'], CarbonImmutable::now()->addDay());
    $second = $manage->grant($property->id, 'second', ['analytics'], CarbonImmutable::now()->addDay());
    $reader = app(ReadSignalConsent::class);
    $payload = ['consent_token' => $first];

    $expired = DB::transaction(fn (): LockedSignalContext => LockedSignalContext::run($reader, $property, $payload, null, function (LockedSignalContext $context) use ($reader, $property, $other, $payload, $second): LockedSignalContext {
        expect($reader->grantFromContext($context, $property, $payload, null)->id)->toBe($context->grantFor($property)->id)
            ->and(fn () => $reader->grantFromContext($context, $property, ['consent_token' => $second], null))->toThrow(SignalConsentDenied::class)
            ->and(fn () => $context->grantFor($other))->toThrow(SignalConsentDenied::class);

        $stack = app(VerifiedSignalContexts::class);
        expect($stack->current())->toBeNull();
        SignalOwnershipGuard::withVerifiedContext($context, function () use ($context, $stack): void {
            expect($stack->current())->toBe($context);
            expect(fn () => SignalOwnershipGuard::withVerifiedContext($context, static fn () => throw new RuntimeException('nested failure')))
                ->toThrow(RuntimeException::class, 'nested failure');
            expect($stack->current())->toBe($context);
        });
        expect($stack->current())->toBeNull();

        return $context;
    }));

    expect(fn () => $expired->grantFor($property))->toThrow(SignalConsentDenied::class);
    $previousScope = app(VerifiedSignalContexts::class);
    app()->forgetScopedInstances();
    expect(app(VerifiedSignalContexts::class))->not->toBe($previousScope)
        ->and(app(VerifiedSignalContexts::class)->current())->toBeNull();
});

it('rejects malformed subject pagination cursors before querying PostgreSQL', function (): void {
    expect(fn () => app(ManageSignalSubject::class)->export('invalid-property', 'subject', 'events', 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'Invalid pagination cursor.');
});

it('withdraws an existing subject once without materializing absent grants and resolves explicit tokens', function (): void {
    $property = consentProperty('native-lifecycle');
    $other = consentProperty('native-other');
    $admin = app(ConsentAdministration::class);
    $read = app(ConsentRead::class);

    expect($admin->withdraw($property->id, 'absent'))->toBeFalse()
        ->and(SignalConsent::query()->count())->toBe(0);

    $token = $admin->grant($property->id, 'device-a', ['analytics'], CarbonImmutable::now()->addDay());
    $second = $admin->grant($property->id, 'device-b', ['analytics'], CarbonImmutable::now()->addDay());
    $revision = $read->revision($property->id, $token);
    expect($revision)->toBeString()
        ->and($read->revision($other->id, $token))->toBeNull()
        ->and($read->revision($property->id, 'invalid'))->toBeNull()
        ->and($admin->withdraw($property->id, 'device-a'))->toBeTrue();

    $decision = SignalConsent::query()->where('status', 'withdrawn')->sole()->decided_at;
    expect($admin->withdraw($property->id, 'device-a'))->toBeFalse()
        ->and(SignalConsent::query()->where('status', 'withdrawn')->sole()->decided_at)->toEqual($decision)
        ->and($read->revision($property->id, $token))->toBeNull()
        ->and($read->revision($property->id, $second))->toBeString()
        ->and(SignalConsent::query()->count())->toBe(2);
});

it('withdraws a subject across active and inactive properties without touching other owners or creating grants', function (): void {
    $first = consentProperty('withdraw-subject-first');
    $second = consentProperty('withdraw-subject-second');
    $empty = consentProperty('withdraw-subject-empty');
    $admin = app(ConsentAdministration::class);
    $read = app(ConsentRead::class);
    $expires = CarbonImmutable::now()->addDay();
    $firstToken = $admin->grant($first->id, 'device', ['analytics'], $expires);
    $secondToken = $admin->grant($second->id, 'device', ['analytics'], $expires);
    $peerToken = $admin->grant($first->id, 'peer', ['analytics'], $expires);
    $second->update(['is_active' => false]);

    $other = User::query()->create(['name' => 'Other', 'email' => 'withdraw-subject-other@example.test', 'password' => 'secret']);
    OwnerContext::withOwner($other, function () use ($admin): void {
        expect($admin->withdrawSubject('device'))->toBe(0);
    });

    expect($admin->withdrawSubject('device'))->toBe(2)
        ->and($admin->withdrawSubject('device'))->toBe(0)
        ->and(SignalConsent::query()->where('tracked_property_id', $empty->id)->count())->toBe(0)
        ->and($read->revision($first->id, $firstToken))->toBeNull()
        ->and($read->revision($first->id, $peerToken))->toBeString();
    $second->update(['is_active' => true]);
    expect($read->revision($second->id, $secondToken))->toBeNull()
        ->and(SignalConsent::query()->where('status', 'withdrawn')->count())->toBe(2);
});

it('preserves explicit rejection and expiry during logout cleanup and validates subjects without properties', function (): void {
    $admin = app(ConsentAdministration::class);
    expect(fn () => $admin->withdrawSubject(''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $admin->withdrawSubject(str_repeat('a', 256)))->toThrow(InvalidArgumentException::class);

    $property = consentProperty('withdraw-inactive');
    $manage = app(ManageSignalConsent::class);
    $manage->reject($property->id, 'rejected-device');
    $manage->grant($property->id, 'expired-device', ['analytics'], CarbonImmutable::now()->addDay());
    $manage->expire($property->id, 'expired-device');
    $before = SignalConsent::query()->orderBy('id')->get()->map->getAttributes()->all();

    expect($admin->withdraw($property->id, 'rejected-device'))->toBeFalse()
        ->and($admin->withdrawSubject('expired-device'))->toBe(0)
        ->and(SignalConsent::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($before);
});
