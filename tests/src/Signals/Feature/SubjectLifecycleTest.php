<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\SubjectAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function subjectProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Subject ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

function subjectLifecycleProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create(['name' => $slug, 'slug' => $slug, 'currency' => 'MYR']);
}

/** @return array<string, mixed> */
function subjectLifecycleSpatialPayload(): array
{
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
}

function subjectLifecycleHeatmapConfig(TrackedProperty $property): void
{
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/catalog',
        'page_version' => 'v1',
    ]]);
}

it('anonymizes a subject while preserving aggregate counts and scrubbing all identifying data', function (): void {
    config()->set('signals.features.privacy.properties.allowlist', ['*']);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);

    $property = subjectProperty('subject-anon');
    subjectLifecycleHeatmapConfig($property);
    $manage = app(ManageSignalConsent::class);
    $subjects = app(SubjectAdministration::class);
    $ingest = app(IngestSignalEvent::class);
    $token = $manage->grant($property->id, 'anon-user', ['analytics', 'marketing', 'identity_linkage', 'experience_recording'], CarbonImmutable::now()->addDay());

    $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'consent_token' => $token,
        'anonymous_id' => 'anon-id-1',
        'external_id' => 'ext-user-1',
        'session_identifier' => 'sess-anon-1',
        'ip_address' => '203.0.113.55',
        'country_code' => 'MY',
        'referrer' => 'https://example.com',
        'utm_source' => 'newsletter',
        'properties' => [
            'plan' => 'pro',
            'campaign' => 'spring',
        ],
    ], trusted: false);

    $ingest->handle($property, subjectLifecycleSpatialPayload() + [
        'consent_token' => $token,
        'anonymous_id' => 'anon-id-1',
        'session_identifier' => 'sess-anon-1',
    ], trusted: false);

    app(AcceptSignalInbox::class)->acceptBatch($property, [[
        'event_name' => 'page_view',
        'idempotency_key' => 'pending-anon-1',
        'consent_token' => $token,
        'session_identifier' => 'sess-anon-1',
    ]], trusted: false);

    $auditBefore = $subjects->export($property->id, 'anon-user', 'consent_events');
    expect($auditBefore['records'])->toHaveCount(1);

    $ctx = new ConsentDecisionContext(method: 'dsar_request', locale: 'en', jurisdiction: 'EU', legalBasis: 'gdpr_erasure');
    $subjects->anonymize($property->id, 'anon-user', $ctx);

    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->sole();
    expect($consent->status)->toBe('anonymized')
        ->and($consent->token_hash)->toBeNull()
        ->and($consent->erased_at)->not->toBeNull();

    expect(SignalIdentity::query()->where('tracked_property_id', $property->id)->count())->toBe(0);

    $session = SignalSession::query()->where('tracked_property_id', $property->id)->sole();
    expect($session->consent_id)->toBeNull()
        ->and($session->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($session->signal_identity_id)->toBeNull()
        ->and($session->session_identifier)->toBeNull()
        ->and($session->ip_address)->toBeNull()
        ->and($session->country_code)->toBeNull()
        ->and($session->referrer)->toBeNull()
        ->and($session->utm_source)->toBeNull();

    $events = SignalEvent::query()->where('tracked_property_id', $property->id)->get();
    expect($events)->toHaveCount(2);

    $pageView = $events->firstWhere('event_name', 'page_view');
    expect($pageView->consent_id)->toBeNull()
        ->and($pageView->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($pageView->signal_identity_id)->toBeNull()
        ->and($pageView->source)->toBeNull()
        ->and($pageView->referrer)->toBeNull()
        ->and($pageView->properties)->toBe(['plan' => 'pro'])
        ->and($pageView->marketing_property_keys)->toBeNull();

    $heatmap = $events->firstWhere('event_name', 'custom.engagement.heatmap.point');
    expect($heatmap->properties)->toBeNull()
        ->and($heatmap->property_types)->toBeNull();

    $inbox = SignalInbox::query()->where('tracked_property_id', $property->id)->sole();
    expect($inbox->status)->toBe('discarded')
        ->and($inbox->failure_code)->toBe('subject_anonymized')
        ->and($inbox->payload)->toBeNull();

    $auditAfter = $subjects->export($property->id, 'anon-user', 'consent_events');
    expect($auditAfter['records'])->toHaveCount(2)
        ->and(collect($auditAfter['records'])->pluck('event_type')->all())->toContain('granted', 'anonymized');
});

it('exports, anonymizes, and deletes a subject across multiple properties', function (): void {
    $p1 = subjectProperty('multi-1');
    $p2 = subjectProperty('multi-2');
    $manage = app(ManageSignalConsent::class);
    $subjects = app(SubjectAdministration::class);
    $ingest = app(IngestSignalEvent::class);

    $t1 = $manage->grant($p1->id, 'shared-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $t2 = $manage->grant($p2->id, 'shared-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $ingest->handle($p1, ['event_name' => 'page_view', 'consent_token' => $t1], trusted: false);
    $ingest->handle($p2, ['event_name' => 'page_view', 'consent_token' => $t2], trusted: false);

    $exported = $subjects->exportSubject('shared-subject', 'events');
    expect($exported)->toHaveKeys([$p1->id, $p2->id]);

    expect($subjects->anonymizeSubject('shared-subject'))->toBe(2);
    expect(SignalEvent::query()->whereIn('tracked_property_id', [$p1->id, $p2->id])->count())->toBe(2);

    expect($subjects->deleteSubject('shared-subject'))->toBe(2);
    expect(SignalConsent::query()->whereIn('tracked_property_id', [$p1->id, $p2->id])->pluck('status')->all())->toBe(['deleted', 'deleted']);
});

it('enforces strict owner boundaries in matchingPropertyIds when owner scoping is disabled', function (): void {
    $owned = subjectProperty('owned-boundary');
    $manage = app(ManageSignalConsent::class);
    $subjects = app(SubjectAdministration::class);
    $manage->grant($owned->id, 'boundary-subject', ['analytics'], CarbonImmutable::now()->addDay());

    config()->set('signals.owner.enabled', false);

    OwnerContext::withOwner(null, function () use ($owned, $manage, $subjects): void {
        $global = subjectProperty('global-boundary');
        $manage->grant($global->id, 'boundary-subject', ['analytics'], CarbonImmutable::now()->addDay());
        expect($global->owner_id)->toBeNull();

        $exported = $subjects->exportSubject('boundary-subject', 'events');
        expect($exported)->toHaveKey($global->id)
            ->and($exported)->not->toHaveKey($owned->id);

        expect($subjects->anonymizeSubject('boundary-subject'))->toBe(1);
        expect($subjects->deleteSubject('boundary-subject'))->toBe(1);
        expect(SignalConsent::query()->where('tracked_property_id', $global->id)->sole()->status)->toBe('deleted')
            ->and(SignalConsent::query()->withoutOwnerScope()->where('tracked_property_id', $owned->id)->sole()->status)->toBe('granted');
    });
});

it('validates ConsentDecisionContext fields before tombstoning consent', function (): void {
    $property = subjectProperty('tombstone-validation');
    $manage = app(ManageSignalConsent::class);
    $subjects = app(SubjectAdministration::class);

    $manage->grant(
        $property->id,
        'validate-subject',
        ['analytics'],
        CarbonImmutable::now()->addDay(),
        new ConsentDecisionContext(policyVersion: null, method: 'banner'),
    );

    expect(fn () => $subjects->anonymize(
        $property->id,
        'validate-subject',
        new ConsentDecisionContext(method: str_repeat('m', 33)),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $subjects->anonymize(
        $property->id,
        'validate-subject',
        new ConsentDecisionContext(locale: str_repeat('l', 17)),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $subjects->delete(
        $property->id,
        'validate-subject',
        new ConsentDecisionContext(jurisdiction: str_repeat('j', 33)),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $subjects->delete(
        $property->id,
        'validate-subject',
        new ConsentDecisionContext(legalBasis: ''),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $subjects->delete(
        $property->id,
        'validate-subject',
        new ConsentDecisionContext(policyVersion: 'mismatch-v9'),
    ))->toThrow(InvalidArgumentException::class);

    expect(SignalConsent::query()->where('tracked_property_id', $property->id)->sole()->status)->toBe('granted');
});

it('does not expose spatial events or pending inbox payloads in generic subject export', function (): void {
    $property = subjectLifecycleProperty('subject-export-spatial');
    subjectLifecycleHeatmapConfig($property);
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $subjects = app(SubjectAdministration::class);
    $token = $manage->grant($property->id, 'spatial-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    $ingest->handle($property, ['event_name' => 'custom.subject', 'consent_token' => $token], false);
    $ingest->handle($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token], false);
    $accept->accept($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token, 'idempotency_key' => 'subject-spatial-inbox'], false);
    $accept->accept($property, ['event_name' => 'custom.subject-inbox', 'consent_token' => $token, 'idempotency_key' => 'subject-regular-inbox'], false);

    $events = $subjects->export($property->id, 'spatial-subject', 'events')['records'];
    $inbox = $subjects->export($property->id, 'spatial-subject', 'inbox')['records'];

    expect(array_column($events, 'event_name'))->toBe(['custom.subject'])
        ->and(array_map(static fn (array $record): ?string => is_array($record['payload'] ?? null) ? ($record['payload']['event_name'] ?? null) : null, $inbox))->toBe(['custom.subject-inbox'])
        ->and(json_encode($events))->not->toContain('heatmap')
        ->and(json_encode($inbox))->not->toContain('heatmap')
        ->and(json_encode($inbox))->not->toContain('x_bp')
        ->and(json_encode($inbox))->not->toContain('scroll_y');
});

it('deletes spatial events and inbox rows on subject erasure without queueing projection work', function (): void {
    $property = subjectLifecycleProperty('subject-erase-spatial');
    subjectLifecycleHeatmapConfig($property);
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);
    $subjects = app(SubjectAdministration::class);
    $token = $manage->grant($property->id, 'spatial-only', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    $ingest->handle($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token], false);
    $accept->accept($property, subjectLifecycleSpatialPayload() + ['consent_token' => $token, 'idempotency_key' => 'erase-spatial-inbox'], false);

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(1)
        ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(1);

    SignalProjectionWork::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->delete();

    $subjects->delete($property->id, 'spatial-only');

    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and(SignalProjectionWork::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->count())->toBe(0)
        ->and($subjects->export($property->id, 'spatial-only', 'events')['records'])->toBeEmpty();
});
