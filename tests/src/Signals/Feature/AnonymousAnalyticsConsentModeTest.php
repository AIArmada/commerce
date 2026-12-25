<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Contracts\PrivacyEvaluationContext;
use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Alerts\Actions\AdministerAlertRule;
use AIArmada\Signals\Features\Alerts\Actions\EvaluateAlertRules;
use AIArmada\Signals\Features\Ingestion\Actions\IdentifySignalIdentity;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\AcquisitionReportRead;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\RetentionReportRead;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Actions\AdministerGoal;
use AIArmada\Signals\Features\Reporting\Actions\AdministerSegment;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    config()->set('signals.integrations.browser.consent.enabled', false);
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.auto_inject', true);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.identify.enabled', true);
    config()->set('signals.integrations.browser.geolocation.enabled', true);
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.owner.enabled', false);
});

function createAnonymousTestProperty(string $slugPrefix = 'anon-prop'): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Anonymous Analytics Property',
        'slug' => $slugPrefix . '-' . Str::lower(Str::random(6)),
        'write_key' => 'wk_' . Str::random(24),
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
}

it('resolves per-purpose analytics policy failing closed for default and invalid configurations', function (): void {
    $resolver = app(PrivacyPolicyResolver::class);
    $context = new PrivacyEvaluationContext;

    config()->set('signals.features.privacy.purposes.analytics', 'required');
    $required = $resolver->resolve($context);
    expect($required->policyFor(SignalPurpose::Analytics))->toBe(PurposePolicy::Required)
        ->and($required->allowsWithoutCredential(SignalPurpose::Analytics))->toBeFalse();

    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    $anonymous = $resolver->resolve($context);
    expect($anonymous->policyFor(SignalPurpose::Analytics))->toBe(PurposePolicy::Anonymous)
        ->and($anonymous->allowsWithoutCredential(SignalPurpose::Analytics))->toBeTrue();

    foreach (['', 'invalid', 'auto', null, 123, true, ['anonymous']] as $invalid) {
        config()->set('signals.features.privacy.purposes.analytics', $invalid);
        $resolved = $resolver->resolve($context);
        expect($resolved->policyFor(SignalPurpose::Analytics))->toBe(PurposePolicy::Required)
            ->and($resolved->errors)->not->toBeEmpty();
    }
});

it('injects the browser tracker and cookies in anonymous mode with zero consent queries and optional purposes disabled', function (): void {
    $property = createAnonymousTestProperty('anon-render');
    config()->set('signals.integrations.browser.tracked_property.slug', $property->slug);
    config()->set('signals.integrations.browser.exclude_paths', ['admin/*']);
    config()->set('signals.integrations.browser.performance.enabled', true);

    $path = '/anon-storefront-' . Str::lower(Str::random(6));
    $this->app['router']->middleware('web')->get($path, static fn () => response('<!doctype html><html><body>Storefront</body></html>'));
    $this->app['router']->middleware('web')->get('/admin/anon-panel', static fn () => response('<!doctype html><html><body>Admin</body></html>'));

    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->get($path);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $consentQueries = array_filter(
        $queries,
        static fn (array $query): bool => str_contains(mb_strtolower($query['query']), 'signal_consents'),
    );

    expect($consentQueries)->toBe([]);

    $response->assertOk()
        ->assertSee('data-signals-tracker="1"', false)
        ->assertSee('data-write-key="' . $property->write_key . '"', false)
        ->assertSee('data-anonymous-id="sigv_', false)
        ->assertSee('data-session-id="sigs_', false)
        ->assertSee('data-enable-performance="true"', false)
        ->assertSee('data-enable-marketing="false"', false)
        ->assertSee('data-enable-heatmaps="false"', false)
        ->assertSee('data-enable-geolocation="false"', false)
        ->assertDontSee('data-consent-revision=', false)
        ->assertDontSee('data-external-id=', false);

    $cookies = array_map(static fn ($cookie): string => $cookie->getName(), $response->headers->getCookies());
    $manager = app(SignalsBrowserContextManager::class);
    expect($cookies)->toContain($manager->visitorCookieName())
        ->and($cookies)->toContain($manager->sessionCookieName());

    $adminResponse = $this->get('/admin/anon-panel')
        ->assertOk()
        ->assertDontSee('data-signals-tracker', false);

    $adminCookies = array_map(static fn ($cookie): string => $cookie->getName(), $adminResponse->headers->getCookies());
    expect($adminCookies)->not->toContain($manager->visitorCookieName())
        ->and($adminCookies)->not->toContain($manager->sessionCookieName());
});

it('ingests anonymous browser-batch events with null consent and deduplicates identities, sessions, and idempotency keys', function (): void {
    $property = createAnonymousTestProperty('anon-batch');
    $now = CarbonImmutable::now()->utc();
    $anonId = 'sigv_' . Str::random(16);
    $sessionId = 'sigs_' . Str::random(16);
    $key1 = 'anon-key-1-' . Str::random(8);
    $key2 = 'anon-key-2-' . Str::random(8);

    $firstBatch = $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [
            [
                'event_name' => 'page_view',
                'event_category' => 'page_view',
                'idempotency_key' => $key1,
                'anonymous_id' => $anonId,
                'session_identifier' => $sessionId,
                'occurred_at' => $now->toISOString(),
                'path' => '/home',
                'referrer' => 'https://ads.example.test',
                'utm_source' => 'google',
                'utm_medium' => 'cpc',
                'utm_campaign' => 'spring',
                'properties' => [
                    'surface' => 'public',
                    'affiliate_code' => 'AFF123',
                ],
            ],
            [
                'event_name' => 'custom.inline.clicked',
                'event_category' => 'interaction',
                'idempotency_key' => $key2,
                'anonymous_id' => $anonId,
                'session_identifier' => $sessionId,
                'occurred_at' => $now->addSeconds(5)->toISOString(),
                'path' => '/products',
                'properties' => [
                    'component' => 'hero',
                    'control' => 'cta',
                ],
            ],
        ],
    ])->assertAccepted();

    expect($firstBatch->json('receipts.0.status'))->toBe('pending')
        ->and($firstBatch->json('receipts.1.status'))->toBe('pending');

    $inboxRows = SignalInbox::query()->where('tracked_property_id', $property->id)->get();
    expect($inboxRows)->toHaveCount(2);

    foreach ($inboxRows as $inboxRow) {
        expect($inboxRow->consent_id)->toBeNull()
            ->and($inboxRow->consent_revision)->toBeNull();
    }

    $result = app(ProcessSignalInbox::class)->run();
    expect($result['processed'])->toBe(2);

    expect(SignalIdentity::query()->where('tracked_property_id', $property->id)->count())->toBe(1)
        ->and(SignalSession::query()->where('tracked_property_id', $property->id)->count())->toBe(1)
        ->and(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(2);

    $identity = SignalIdentity::query()->where('tracked_property_id', $property->id)->sole();
    $session = SignalSession::query()->where('tracked_property_id', $property->id)->sole();
    $events = SignalEvent::query()->where('tracked_property_id', $property->id)->orderBy('occurred_at')->get();

    expect($identity->consent_id)->toBeNull()
        ->and($identity->anonymous_id)->toBe($anonId)
        ->and($identity->external_id)->toBeNull()
        ->and($identity->email)->toBeNull()
        ->and($session->consent_id)->toBeNull()
        ->and($session->referrer)->toBeNull()
        ->and($session->utm_source)->toBeNull()
        ->and($session->utm_medium)->toBeNull()
        ->and($session->utm_campaign)->toBeNull()
        ->and($events[0]->consent_id)->toBeNull()
        ->and($events[0]->referrer)->toBeNull()
        ->and($events[0]->source)->toBeNull()
        ->and($events[0]->properties)->toEqual(['surface' => 'public'])
        ->and($events[1]->consent_id)->toBeNull()
        ->and($events[1]->properties)->toEqual(['component' => 'hero', 'control' => 'cta']);

    $duplicate = $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'idempotency_key' => $key1,
            'anonymous_id' => $anonId,
            'session_identifier' => $sessionId,
            'path' => '/home',
        ]],
    ])->assertAccepted();

    expect($duplicate->json('receipts.0.duplicate'))->toBeTrue()
        ->and(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(2);

    expect(fn () => SignalIdentity::query()->create([
        'tracked_property_id' => $property->id,
        'consent_id' => null,
        'consent_basis' => 'anonymous',
        'anonymous_id' => $anonId,
    ]))->toThrow(Throwable::class);
});

it('handles anonymous browser-event, pageview, identify, geolocation, and heatmap boundaries strictly', function (): void {
    $property = createAnonymousTestProperty('anon-endpoints');
    $anonId = 'sigv_' . Str::random(16);
    $sessionId = 'sigs_' . Str::random(16);

    $this->postJson('/api/signals/collect/pageview', [
        'write_key' => $property->write_key,
        'anonymous_id' => $anonId,
        'session_identifier' => $sessionId,
        'path' => '/welcome',
        'url' => 'https://example.test/welcome',
        'referrer' => 'https://ref.example.test',
        'utm_source' => 'newsletter',
    ])->assertAccepted();

    $this->postJson('/api/signals/collect/browser-event', [
        'write_key' => $property->write_key,
        'event_name' => 'custom.cta.clicked',
        'event_category' => 'interaction',
        'anonymous_id' => $anonId,
        'session_identifier' => $sessionId,
        'properties' => ['component' => 'banner'],
    ])->assertAccepted();

    $this->postJson('/api/signals/collect/identify', [
        'write_key' => $property->write_key,
        'anonymous_id' => $anonId,
    ])->assertAccepted();

    expect(fn () => app(IdentifySignalIdentity::class)->handle($property, [
        'anonymous_id' => $anonId,
        'external_id' => 'user-123',
    ]))->toThrow(SignalConsentDenied::class);

    expect(fn () => app(IdentifySignalIdentity::class)->handle($property, [
        'anonymous_id' => $anonId,
        'email' => 'user@example.test',
    ]))->toThrow(SignalConsentDenied::class);

    expect(fn () => app(IdentifySignalIdentity::class)->handle($property, [
        'anonymous_id' => $anonId,
        'traits' => ['channel' => 'web'],
    ]))->toThrow(SignalConsentDenied::class);

    $this->postJson('/api/signals/collect/geo', [
        'write_key' => $property->write_key,
        'session_identifier' => $sessionId,
        'latitude' => 3.139,
        'longitude' => 101.6869,
    ])->assertAccepted();

    $session = SignalSession::query()->where('tracked_property_id', $property->id)->sole();
    expect($session->consent_id)->toBeNull()
        ->and($session->latitude)->toBeNull()
        ->and($session->longitude)->toBeNull()
        ->and($session->referrer)->toBeNull()
        ->and($session->utm_source)->toBeNull();

    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'v1',
    ]]);

    $heatmap = $this->withHeaders(['Origin' => 'https://storefront.example'])->postJson('https://storefront.example/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'idempotency_key' => 'hm-' . Str::random(8),
            'anonymous_id' => $anonId,
            'session_identifier' => $sessionId,
            'path' => '/',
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
        ]],
    ])->assertAccepted();

    expect($heatmap->json('receipts.0.status'))->toBe('rejected')
        ->and($heatmap->json('receipts.0.code'))->toBe('consent_denied');
});

it('fails closed when any explicit consent credential is forged, revoked, mismatched, or in query string', function (): void {
    $property = createAnonymousTestProperty('anon-explicit');
    [$revokedToken, $activeToken] = OwnerContext::withOwner(null, function () use ($property): array {
        $revoked = app(ManageSignalConsent::class)->grant($property->id, 'revoked-subject', ['analytics'], CarbonImmutable::now()->addDay());
        app(ManageSignalConsent::class)->withdraw($property->id, 'revoked-subject');
        $active = app(ManageSignalConsent::class)->grant($property->id, 'active-subject', ['analytics'], CarbonImmutable::now()->addDay());

        return [$revoked, $active];
    });
    $forgedToken = str_repeat('a', 64);
    $wrongRevision = str_repeat('b', 64);

    $batch = $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [
            [
                'event_name' => 'page_view',
                'idempotency_key' => 'forged-1',
                'consent_token' => $forgedToken,
            ],
            [
                'event_name' => 'page_view',
                'idempotency_key' => 'revoked-1',
                'consent_token' => $revokedToken,
            ],
            [
                'event_name' => 'page_view',
                'idempotency_key' => 'mismatch-1',
                'consent_token' => $activeToken,
                'consent_revision' => $wrongRevision,
            ],
            [
                'event_name' => 'page_view',
                'idempotency_key' => 'valid-anon-1',
            ],
        ],
    ])->assertAccepted();

    expect($batch->json('receipts.0.code'))->toBe('consent_denied')
        ->and($batch->json('receipts.1.code'))->toBe('consent_denied')
        ->and($batch->json('receipts.2.code'))->toBe('consent_denied')
        ->and($batch->json('receipts.3.status'))->toBe('pending');

    $this->postJson('/api/signals/collect/browser-batch?consent_token=' . $forgedToken, [
        'write_key' => $property->write_key,
        'events' => [['event_name' => 'page_view', 'idempotency_key' => 'qs-1']],
    ])->assertUnprocessable();

    $request = request()->duplicate(['consent_token' => $forgedToken]);
    app()->instance('request', $request);
    expect(app(ConsentRead::class)->allows($property->id))->toBeFalse();

    $attrRequest = request()->duplicate();
    $attrRequest->attributes->set('signals.consent_token', $forgedToken);
    app()->instance('request', $attrRequest);
    expect(app(ConsentRead::class)->allows($property->id))->toBeFalse();
});

it('discards queued anonymous inbox receipts when switching back to required consent mode', function (): void {
    $property = createAnonymousTestProperty('anon-switch');

    $this->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'idempotency_key' => 'queued-before-switch',
            'anonymous_id' => 'sigv_switch_1',
            'session_identifier' => 'sigs_switch_1',
        ]],
    ])->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    config()->set('signals.features.privacy.purposes.analytics', 'required');

    $result = app(ProcessSignalInbox::class)->run();
    expect($result['discarded'])->toBe(1)
        ->and(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0);

    $receipt = SignalInbox::query()->where('tracked_property_id', $property->id)->sole();
    expect($receipt->status)->toBe('discarded')
        ->and($receipt->failure_code)->toBe('consent_unavailable');
});

it('projects and reports anonymous null-consent telemetry across dashboard, analytics, segments, cohort, acquisition, goals, alerts, exports, and pruning', function (): void {
    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    OwnerContext::withOwner(null, function () use ($owner): void {
        $property = createAnonymousTestProperty('anon-reports');
        $today = CarbonImmutable::now()->utc()->subMinutes(10);
        $anonId = 'sigv_report_1';
        $sessionId = 'sigs_report_1';

        $this->postJson('/api/signals/collect/browser-batch', [
            'write_key' => $property->write_key,
            'events' => [
                [
                    'event_name' => 'page_view',
                    'event_category' => 'page_view',
                    'idempotency_key' => 'rep-1',
                    'anonymous_id' => $anonId,
                    'session_identifier' => $sessionId,
                    'occurred_at' => $today->toISOString(),
                    'path' => '/landing',
                ],
                [
                    'event_name' => 'custom.cta.clicked',
                    'event_category' => 'conversion',
                    'idempotency_key' => 'rep-2',
                    'anonymous_id' => $anonId,
                    'session_identifier' => $sessionId,
                    'occurred_at' => $today->addMinutes(2)->toISOString(),
                    'path' => '/done',
                ],
            ],
        ])->assertAccepted();

        expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);
        app(ProcessSignalProjections::class)->run();

        $from = $today->toDateString();
        $to = $today->toDateString();

        $summary = app(DashboardRead::class)->summary($property->id, $today->startOfDay(), $today->endOfDay());
        expect($summary['events'])->toBe(2)
            ->and($summary['visitors'])->toBe(1)
            ->and($summary['sessions'])->toBe(1)
            ->and($summary['conversions'])->toBe(1);

        $segmentId = app(AdministerSegment::class)->create([
            'tracked_property_id' => $property->id,
            'name' => 'Converted Anonymous',
            'slug' => 'converted-anon-' . Str::lower(Str::random(5)),
            'membership_type' => 'cohort',
            'conditions' => [['field' => 'event_category', 'operator' => 'equals', 'value' => 'conversion']],
            'is_active' => true,
        ]);

        $query = new AnalyticsQuery(
            from: $from,
            until: $to,
            propertyId: $property->id,
            segmentId: $segmentId,
            metric: 'count',
        );
        $analytics = app(AnalyticsRead::class)->query($query);
        expect((int) $analytics['rows'][0]['value'])->toBe(2);

        $acquisition = app(AcquisitionReportRead::class)->summary($property->id, $from, $to);
        expect($acquisition)->toHaveKeys(['attributed_events', 'visitors', 'conversions', 'campaigns'])
            ->and($acquisition['campaigns'])->toBe(0);

        $retention = app(RetentionReportRead::class)->report($property->id, $from, $to);
        expect($retention['summary']['identities'])->toBe(1)
            ->and($retention['rows'])->toBeArray();

        $goalId = app(AdministerGoal::class)->create([
            'tracked_property_id' => $property->id,
            'name' => 'CTA Goal',
            'slug' => 'cta-goal-' . Str::lower(Str::random(5)),
            'goal_type' => 'event',
            'event_name' => 'custom.cta.clicked',
            'is_active' => true,
        ]);
        expect($goalId)->toBeString()->not->toBe('');

        $ruleId = app(AdministerAlertRule::class)->create([
            'tracked_property_id' => $property->id,
            'name' => 'High Events',
            'slug' => 'high-events-' . Str::lower(Str::random(5)),
            'metric_key' => 'events',
            'operator' => '>=',
            'threshold' => 1,
            'timeframe_minutes' => 1440,
            'cooldown_minutes' => 60,
            'severity' => 'info',
            'channels' => ['database'],
            'is_active' => true,
        ]);
        $alerts = app(EvaluateAlertRules::class)->handle(ruleId: $ruleId);
        expect($alerts)->toBeArray()->toHaveKey('processed');

        Gate::define('signal-report.view', static fn (): bool => true);
        Gate::define('signal-report.export', static fn (): bool => true);
        $exportQuery = new AnalyticsQuery(from: $from, until: $to, propertyId: $property->id, metric: 'count');
        $exportRows = app(AnalyticsRead::class)->queryForExport($exportQuery);
        expect((int) $exportRows['rows'][0]['value'])->toBe(2);

        $exportId = app(RequestReportExport::class)->run($exportQuery, 'json', $owner);
        expect(SignalReportExport::query()->find($exportId)?->status)->toBe('pending');

        $pruned = app(PruneSignalTelemetry::class)->run(batchSize: 50);
        expect($pruned)->toBeArray()->toHaveKey('total')
            ->and($pruned['total'])->toBeInt();
    });
});
