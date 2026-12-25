<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Contracts\PrivacyEvaluationContext;
use AIArmada\Signals\Contracts\PrivacyPolicyResolver;
use AIArmada\Signals\Contracts\ResolvedPrivacyPolicy;
use AIArmada\Signals\Contracts\ReverseGeocoderContract;
use AIArmada\Signals\Data\GeocodingResult;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\CaptureSignalGeolocation;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Actions\SignalLocationResolverPipeline;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentAdministration;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Api\ConsentDecisionContext;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\IngestionHealthRead;
use AIArmada\Signals\Features\Ingestion\Api\PageSnapshotStatus;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Api\PurposePolicy;
use AIArmada\Signals\Features\Ingestion\Api\SignalPurpose;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalPageSnapshot;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    config()->set('signals.features.privacy.policy_version', null);
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'required',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'required',
        'experience_recording' => 'required',
    ]);
    config()->set('signals.features.privacy.browser_signals', [
        'gpc_mode' => 'suppress_implicit',
        'gpc_suppressed_purposes' => [
            'marketing',
            'identity_linkage',
            'precise_location',
            'experience_recording',
        ],
        'dnt_mode' => 'ignore',
        'dnt_suppressed_purposes' => [
            'marketing',
            'identity_linkage',
            'precise_location',
            'experience_recording',
        ],
    ]);
    config()->set('signals.integrations.browser.enabled', true);
    config()->set('signals.integrations.browser.consent.enabled', false);
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.integrations.browser.identify.enabled', true);
    config()->set('signals.integrations.browser.geolocation.enabled', true);
    config()->set('signals.features.geolocation.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.enabled', true);
    config()->set('signals.features.geolocation.reverse_geocode.async', false);
});

function privacyHeatmapPage(TrackedProperty $property, string $path, string $version = 'v1'): void
{
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => $path,
        'page_version' => $version,
    ]]);
}

function privacyHeatmapPoint(array $overrides = []): array
{
    return array_replace([
        'page_version' => 'v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1200,
        'viewport_height' => 800,
        'document_width' => 1200,
        'document_height' => 1800,
        'scroll_x' => 0,
        'scroll_y' => 900,
        'x_bp' => 5000,
        'y_bp' => 5000,
        'view_id' => (string) Str::uuid(),
        'rage' => false,
        'dead' => false,
    ], $overrides);
}

function privacyHeatmapSnapshot(TrackedProperty $property, string $path): void
{
    SignalPageSnapshot::query()->create([
        'tracked_property_id' => $property->id,
        'owner_type' => $property->owner_type,
        'owner_id' => $property->owner_id,
        'path' => $path,
        'page_version' => 'v1',
        'viewport_bucket' => 'desktop',
        'viewport_width' => 1440,
        'viewport_height' => 900,
        'document_width' => 1440,
        'document_height' => 1800,
        'image_width' => 1440,
        'image_height' => 1800,
        'status' => PageSnapshotStatus::Ready,
        'requested_at' => CarbonImmutable::now(),
        'expires_at' => CarbonImmutable::now()->addDays(30),
    ]);
}

function privacyProperty(string $prefix = 'privacy'): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Privacy Policy Property',
        'slug' => $prefix . '-' . Str::lower(Str::random(6)),
        'write_key' => 'wk_' . Str::random(24),
        'type' => 'website',
        'timezone' => 'UTC',
        'currency' => 'MYR',
        'is_active' => true,
    ]);
}

it('defaults all five purposes to required and fails closed on invalid policy configuration', function (): void {
    $posture = app(PrivacyPostureRead::class)->current();

    expect($posture->errors)->toBe([])
        ->and($posture->policyVersion)->toBeNull();

    foreach (SignalPurpose::cases() as $purpose) {
        expect($posture->policyFor($purpose))->toBe(PurposePolicy::Required);
    }

    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'invalid_mode',
        'marketing' => 'anonymous',
        'identity_linkage' => 'anonymous',
        'precise_location' => 'anonymous',
        'experience_recording' => 'anonymous',
        'unknown_purpose' => 'exempt',
    ]);

    $invalid = app(PrivacyPostureRead::class)->current();

    foreach (SignalPurpose::cases() as $purpose) {
        expect($invalid->policyFor($purpose))->toBe(PurposePolicy::Required);
    }

    expect($invalid->errors)->toHaveCount(6);

    config()->set('signals.features.privacy.purposes.analytics', 'exempt');
    config()->set('signals.features.privacy.policy_version', 'bad version with spaces');
    $invalidVersion = app(PrivacyPostureRead::class)->current();

    expect($invalidVersion->policyFor(SignalPurpose::Analytics))->toBe(PurposePolicy::Required)
        ->and($invalidVersion->errors)->not->toBeEmpty();

    config()->set('signals.features.privacy.policy_version', null);
    config()->set('signals.features.privacy.browser_signals.gpc_mode', 'bogus');
    $invalidSignal = app(PrivacyPostureRead::class)->current();

    expect($invalidSignal->gpcMode)->toBe('suppress_implicit')
        ->and($invalidSignal->errors)->not->toBeEmpty();
});

it('enforces the database CHECK constraint between consent_basis and consent_id across telemetry tables', function (): void {
    $property = privacyProperty('check-constraint');
    $fakeConsentId = (string) Str::uuid();
    $now = CarbonImmutable::now()->toIso8601String();

    expect(fn () => DB::table((new SignalEvent)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'tracked_property_id' => $property->id,
        'consent_id' => null,
        'consent_basis' => 'consent',
        'occurred_at' => $now,
        'event_name' => 'page_view',
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table((new SignalEvent)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'tracked_property_id' => $property->id,
        'consent_id' => $fakeConsentId,
        'consent_basis' => 'exempt',
        'occurred_at' => $now,
        'event_name' => 'page_view',
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table((new SignalSession)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'tracked_property_id' => $property->id,
        'consent_id' => null,
        'consent_basis' => 'consent',
        'started_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table((new SignalIdentity)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'tracked_property_id' => $property->id,
        'consent_id' => $fakeConsentId,
        'consent_basis' => 'anonymous',
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table((new SignalInbox)->getTable())->insert([
        'id' => (string) Str::uuid(),
        'tracked_property_id' => $property->id,
        'consent_id' => null,
        'consent_basis' => 'anonymized',
        'ingestion_source' => 'browser',
        'idempotency_key' => 'invalid-basis',
        'status' => 'pending',
        'available_at' => $now,
        'occurred_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);
});

it('enforces the policy matrix across anonymous, exempt, hybrid, disabled, and invalid credentials', function (): void {
    $property = privacyProperty('matrix');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);

    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'required',
        'identity_linkage' => 'exempt',
        'precise_location' => 'disabled',
        'experience_recording' => 'exempt',
    ]);

    $marketingOnlyToken = $manage->grant($property->id, 'marketing-only', [SignalPurpose::Marketing], CarbonImmutable::now()->addDays(10));
    expect(app(ConsentRead::class)->allows($property->id, SignalPurpose::Marketing))->toBeFalse();

    $anonEvent = $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'anonymous_id' => 'anon-1',
        'session_identifier' => 'sess-1',
        'external_id' => 'ext-exempt-1',
        'utm_source' => 'ads',
    ], trusted: false);

    expect($anonEvent->consent_id)->toBeNull()
        ->and($anonEvent->consent_basis)->toBe(ConsentBasis::Anonymous->value)
        ->and($anonEvent->source)->toBeNull();

    $identity = SignalIdentity::query()->whereKey($anonEvent->signal_identity_id)->sole();
    expect($identity->consent_basis)->toBe(ConsentBasis::Anonymous->value)
        ->and($identity->external_id)->toBe('ext-exempt-1');

    $hybridEvent = $ingest->handle($property, [
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'consent_token' => $marketingOnlyToken,
        'anonymous_id' => 'hybrid-1',
        'session_identifier' => 'sess-hybrid-1',
        'utm_source' => 'newsletter',
    ], trusted: false);

    expect($hybridEvent->consent_id)->not->toBeNull()
        ->and($hybridEvent->consent_basis)->toBe(ConsentBasis::Consent->value)
        ->and($hybridEvent->source)->toBe('newsletter');

    privacyHeatmapPage($property, '/');

    $heatmap = $ingest->handle($property, [
        'event_name' => 'custom.engagement.heatmap.point',
        'event_category' => 'engagement',
        'path' => '/',
        'anonymous_id' => 'anon-1',
        'session_identifier' => 'sess-1',
        'properties' => privacyHeatmapPoint(),
    ], trusted: false);

    expect($heatmap->consent_id)->toBeNull()
        ->and($heatmap->consent_basis)->toBe(ConsentBasis::Exempt->value);

    expect(fn () => $manage->grant($property->id, 'disabled-subject', [SignalPurpose::PreciseLocation], CarbonImmutable::now()->addDay()))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => str_repeat('f', 64),
    ], trusted: false))->toThrow(SignalConsentDenied::class);
});

it('denies disabled purposes even when a live grant already includes them', function (): void {
    $property = privacyProperty('disabled-grant');
    $manage = app(ManageSignalConsent::class);
    $token = $manage->grant($property->id, 'full-grant', [SignalPurpose::Analytics, SignalPurpose::Marketing], CarbonImmutable::now()->addDays(5));

    config()->set('signals.features.privacy.purposes.analytics', 'disabled');

    expect(fn () => app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
    ], trusted: false))->toThrow(SignalConsentDenied::class);
});

it('applies GPC and DNT modes ignore, suppress_implicit, and override_all accurately', function (): void {
    $property = privacyProperty('gpc-dnt');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);

    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'anonymous',
        'marketing' => 'exempt',
        'identity_linkage' => 'exempt',
        'precise_location' => 'required',
        'experience_recording' => 'exempt',
    ]);

    $explicitToken = $manage->grant($property->id, 'gpc-explicit', [SignalPurpose::Analytics, SignalPurpose::Marketing], CarbonImmutable::now()->addDays(5));

    $request = Request::create('/collect', 'POST', server: ['HTTP_SEC_GPC' => '1']);
    app()->instance('request', $request);

    $posture = app(PrivacyPostureRead::class)->current($property->id);
    expect($posture->gpcActive)->toBeTrue()
        ->and($posture->gpcApplied)->toBeTrue()
        ->and($posture->warnings)->not->toBeEmpty();

    $implicitSuppressed = $ingest->handle($property, [
        'event_name' => 'page_view',
        'utm_source' => 'promo',
        'external_id' => 'should-strip',
    ], trusted: false);
    expect($implicitSuppressed->source)->toBeNull();

    $explicitHonored = $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $explicitToken,
        'utm_source' => 'explicit-promo',
    ], trusted: false);
    expect($explicitHonored->source)->toBe('explicit-promo');

    config()->set('signals.features.privacy.browser_signals.gpc_mode', 'override_all');
    $overridden = $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $explicitToken,
        'utm_source' => 'must-strip',
    ], trusted: false);
    expect($overridden->source)->toBeNull();

    $dntRequest = Request::create('/collect', 'POST', server: ['HTTP_DNT' => '1']);
    app()->instance('request', $dntRequest);

    $ignored = $ingest->handle($property, [
        'event_name' => 'page_view',
        'utm_source' => 'dnt-ignored',
    ], trusted: false);
    expect($ignored->source)->toBe('dnt-ignored');

    config()->set('signals.features.privacy.browser_signals.dnt_mode', 'suppress_implicit');
    $dntSuppressed = $ingest->handle($property, [
        'event_name' => 'page_view',
        'utm_source' => 'dnt-blocked',
    ], trusted: false);
    expect($dntSuppressed->source)->toBeNull();
});

it('enforces policy_version matching on grant creation, ingestion, inbox processing, and reporting', function (): void {
    $property = privacyProperty('policy-version');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $accept = app(AcceptSignalInbox::class);

    config()->set('signals.features.privacy.policy_version', '2026-01');

    expect(fn () => $manage->grant(
        $property->id,
        'forged-version',
        [SignalPurpose::Analytics],
        CarbonImmutable::now()->addDays(5),
        new ConsentDecisionContext(policyVersion: '2025-01'),
    ))->toThrow(InvalidArgumentException::class);

    $tokenV1 = $manage->grant(
        $property->id,
        'versioned-subject',
        [SignalPurpose::Analytics, SignalPurpose::ExperienceRecording],
        CarbonImmutable::now()->addDays(5),
        new ConsentDecisionContext(policyVersion: '2026-01', method: 'banner', locale: 'en_MY', jurisdiction: 'MY'),
    );

    $accept->accept($property, [
        'event_name' => 'page_view',
        'idempotency_key' => 'pv-v1-queued',
        'consent_token' => $tokenV1,
    ], trusted: false);

    $consentRow = SignalConsent::query()->where('tracked_property_id', $property->id)->sole();
    expect($consentRow->policy_version)->toBe('2026-01')
        ->and($consentRow->decision_method)->toBe('banner')
        ->and($consentRow->locale)->toBe('en_MY')
        ->and($consentRow->jurisdiction)->toBe('MY');

    config()->set('signals.features.privacy.policy_version', '2026-02');

    expect(fn () => $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $tokenV1,
    ], trusted: false))->toThrow(SignalConsentDenied::class);

    $processed = app(ProcessSignalInbox::class)->run();
    expect($processed['discarded'])->toBe(1);

    $tokenV2 = $manage->grant(
        $property->id,
        'versioned-subject',
        [SignalPurpose::Analytics],
        CarbonImmutable::now()->addDays(5),
    );
    $event = $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $tokenV2,
    ], trusted: false);

    expect($event->consent_basis)->toBe(ConsentBasis::Consent->value);
});

it('records immutable append-only signal_consent_events across the full consent lifecycle', function (): void {
    $property = privacyProperty('audit-events');
    $admin = app(ConsentAdministration::class);

    $context = new ConsentDecisionContext(method: 'preference_center', locale: 'en', jurisdiction: 'EU', legalBasis: 'consent');
    $admin->grant($property->id, 'audit-subject', [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(30), $context);
    $admin->grant($property->id, 'audit-subject', [SignalPurpose::Analytics, SignalPurpose::Marketing], CarbonImmutable::now()->addDays(60), $context);
    $admin->withdraw($property->id, 'audit-subject', $context);
    $admin->reject($property->id, 'audit-subject', $context);

    $admin->grant($property->id, 'expire-subject', [SignalPurpose::Analytics], CarbonImmutable::now()->addSecond());
    $this->travel(5)->seconds();
    app(PruneSignalTelemetry::class)->run();

    $admin->grant($property->id, 'erase-subject', [SignalPurpose::Marketing], CarbonImmutable::now()->addDays(10));
    app(ManageSignalSubject::class)->anonymize($property->id, 'erase-subject');

    $admin->grant($property->id, 'delete-subject', [SignalPurpose::Marketing], CarbonImmutable::now()->addDays(10));
    app(ManageSignalSubject::class)->delete($property->id, 'delete-subject');

    $events = SignalConsentEvent::query()->where('tracked_property_id', $property->id)->orderBy('created_at')->orderBy('id')->get();
    $types = $events->pluck('event_type')->all();

    expect($types)->toContain('granted', 'updated', 'withdrawn', 'rejected', 'expired', 'anonymized', 'deleted');

    $first = $events->first();
    expect($first->toArray())->not->toHaveKey('subject_hash')
        ->and(fn () => $first->update(['status' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $first->delete())->toThrow(LogicException::class);

    $updated = $events->firstWhere('event_type', 'updated');
    expect($updated->previous_status)->toBe('granted')
        ->and($updated->previous_purposes)->toBe(['analytics'])
        ->and($updated->purposes)->toBe(['analytics', 'marketing'])
        ->and($updated->decision_method)->toBe('preference_center');
});

it('supports exempt heatmap and precise geography reporting with actor-keyed cohort suppression and custom resolver binding', function (): void {
    $property = privacyProperty('exempt-reporting');
    $ingest = app(IngestSignalEvent::class);
    $manage = app(ManageSignalConsent::class);

    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'exempt',
        'marketing' => 'required',
        'identity_linkage' => 'required',
        'precise_location' => 'exempt',
        'experience_recording' => 'exempt',
    ]);

    app()->singleton(ReverseGeocoderContract::class, static fn (): ReverseGeocoderContract => new class implements ReverseGeocoderContract
    {
        public function reverseGeocode(float $latitude, float $longitude): GeocodingResult
        {
            return new GeocodingResult(countryCode: 'MY', countryName: 'Malaysia', state: 'Selangor', city: 'Petaling Jaya', postcode: '47800', formattedAddress: 'PJ');
        }

        public function getProviderName(): string
        {
            return 'test-geocoder';
        }
    });
    app()->forgetInstance(SignalLocationResolverPipeline::class);

    privacyHeatmapPage($property, '/exempt');
    privacyHeatmapSnapshot($property, '/exempt');

    $today = CarbonImmutable::now()->toDateString();

    for ($i = 1; $i <= 5; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/exempt',
            'anonymous_id' => 'exempt-anon-' . $i,
            'session_identifier' => 'exempt-sess-' . $i,
        ], trusted: false);

        $heatmapEvent = $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/exempt',
            'anonymous_id' => 'exempt-anon-' . $i,
            'session_identifier' => 'exempt-sess-' . $i,
            'properties' => privacyHeatmapPoint(),
        ], trusted: false);

        expect($heatmapEvent->consent_id)->toBeNull()
            ->and($heatmapEvent->consent_basis)->toBe(ConsentBasis::Exempt->value);

        app(CaptureSignalGeolocation::class)->handle([
            'session_identifier' => 'exempt-sess-' . $i,
            'latitude' => 3.1073,
            'longitude' => 101.6067,
        ], $property);

        $session = SignalSession::query()->where('tracked_property_id', $property->id)->where('session_identifier', 'exempt-sess-' . $i)->sole();
        expect($session->consent_id)->toBeNull()
            ->and($session->consent_basis)->toBe(ConsentBasis::Exempt->value)
            ->and($session->latitude)->toEqualWithDelta(3.1073, 0.0001)
            ->and($session->longitude)->toEqualWithDelta(101.6067, 0.0001);

        $session->update([
            'resolved_country_code' => 'MY',
            'resolved_country_name' => 'Malaysia',
            'resolved_state' => 'Selangor',
            'resolved_city' => 'Petaling Jaya',
            'resolved_postcode' => '47800',
            'resolved_formatted_address' => 'PJ',
            'reverse_geocode_provider' => 'test-geocoder',
            'reverse_geocoded_at' => CarbonImmutable::now(),
        ]);
    }

    $heatmapResult = app(HeatmapRead::class)->query(new HeatmapQuery($today, $today, $property->id, '/exempt', 'v1', HeatmapViewport::Desktop));

    $geoRows = app(AnalyticsRead::class)->query(new AnalyticsQuery(
        from: $today,
        until: $today,
        propertyId: $property->id,
        dimensions: ['city'],
    ))['rows'];

    expect($heatmapResult->status)->toBe(HeatmapResultStatus::Ready)
        ->and($heatmapResult->bins)->toHaveCount(1)
        ->and($heatmapResult->bins[0]->clicks)->toBe(5)
        ->and($heatmapResult->bins[0]->actors)->toBe(5)
        ->and($geoRows)->toBe([['dimensions' => ['city' => 'Petaling Jaya'], 'value' => '5']]);

    config()->set('signals.features.privacy.purposes.experience_recording', 'required');
    config()->set('signals.features.privacy.purposes.precise_location', 'required');

    $requiredHeatmap = app(HeatmapRead::class)->query(new HeatmapQuery($today, $today, $property->id, '/exempt', 'v1', HeatmapViewport::Desktop));

    expect($requiredHeatmap->status)->toBe(HeatmapResultStatus::NoData)
        ->and($requiredHeatmap->bins)->toBe([])
        ->and(app(AnalyticsRead::class)->query(new AnalyticsQuery(
            from: $today,
            until: $today,
            propertyId: $property->id,
            dimensions: ['city'],
        ))['rows'])->toBe([]);

    config()->set('signals.features.privacy.policy_version', '2026-01');
    $versionedToken = $manage->grant(
        $property->id,
        'geo-versioned',
        [SignalPurpose::Analytics, SignalPurpose::PreciseLocation],
        CarbonImmutable::now()->addDays(5),
    );
    $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $versionedToken,
        'session_identifier' => 'geo-versioned-sess',
    ], trusted: false);
    app(CaptureSignalGeolocation::class)->handle([
        'consent_token' => $versionedToken,
        'session_identifier' => 'geo-versioned-sess',
        'latitude' => 3.1073,
        'longitude' => 101.6067,
    ], $property);
    $versionedSession = SignalSession::query()->where('tracked_property_id', $property->id)->where('session_identifier', 'geo-versioned-sess')->sole();
    expect($versionedSession->latitude)->toEqualWithDelta(3.1073, 0.0001);

    app()->bind(PrivacyPolicyResolver::class, static fn (): PrivacyPolicyResolver => new class implements PrivacyPolicyResolver
    {
        public function resolve(PrivacyEvaluationContext $context): ResolvedPrivacyPolicy
        {
            $policies = array_fill_keys(SignalPurpose::values(), PurposePolicy::Disabled);

            return new ResolvedPrivacyPolicy(
                policies: $policies,
                basePolicies: $policies,
                policyVersion: 'custom-v1',
                profile: 'custom',
                gpcActive: $context->gpcActive,
                dntActive: $context->dntActive,
                gpcApplied: false,
                dntApplied: false,
                gpcMode: 'ignore',
                dntMode: 'ignore',
            );
        }
    });

    $health = app(IngestionHealthRead::class)->snapshot($property->id);
    expect($health['privacy']['policy_version'])->toBe('custom-v1')
        ->and($health['privacy']['profile'])->toBe('custom')
        ->and($health['privacy']['policies']['analytics'])->toBe('disabled');
});

it('enforces configurable consent expiry cap up to 730 days', function (): void {
    $property = privacyProperty('expiry-cap');
    $manage = app(ManageSignalConsent::class);

    config()->set('signals.integrations.browser.consent.max_expiry_days', 30);

    expect(fn () => $manage->grant($property->id, 'too-long', [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(31)))
        ->toThrow(InvalidArgumentException::class);

    $token = $manage->grant($property->id, 'within-cap', [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(30));
    expect($token)->toHaveLength(64);

    config()->set('signals.integrations.browser.consent.max_expiry_days', 9999);
    expect(fn () => $manage->grant($property->id, 'over-hard-cap', [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(731)))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps hybrid exempt rows readable under a live analytics-only grant and does not scrub exempt data on consent update', function (): void {
    $property = privacyProperty('hybrid-exempt-live');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);

    config()->set('signals.features.privacy.policy_version', '2026-hybrid');
    config()->set('signals.features.privacy.purposes', [
        'analytics' => 'required',
        'marketing' => 'exempt',
        'identity_linkage' => 'exempt',
        'precise_location' => 'exempt',
        'experience_recording' => 'exempt',
    ]);

    app()->singleton(ReverseGeocoderContract::class, static fn (): ReverseGeocoderContract => new class implements ReverseGeocoderContract
    {
        public function reverseGeocode(float $latitude, float $longitude): GeocodingResult
        {
            return new GeocodingResult(countryCode: 'MY', countryName: 'Malaysia', state: 'Selangor', city: 'Shah Alam', postcode: '40000', formattedAddress: 'SA');
        }

        public function getProviderName(): string
        {
            return 'test-geocoder';
        }
    });
    app()->forgetInstance(SignalLocationResolverPipeline::class);

    privacyHeatmapPage($property, '/hybrid');
    privacyHeatmapSnapshot($property, '/hybrid');

    $today = CarbonImmutable::now()->toDateString();
    $tokens = [];

    for ($i = 1; $i <= 5; $i++) {
        $token = $manage->grant($property->id, 'hybrid-subject-' . $i, [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(10));
        $tokens[] = $token;

        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/hybrid',
            'consent_token' => $token,
            'anonymous_id' => 'hybrid-anon-' . $i,
            'external_id' => 'hybrid-ext-' . $i,
            'session_identifier' => 'hybrid-sess-' . $i,
            'utm_source' => 'newsletter',
        ], trusted: false);

        $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'path' => '/hybrid',
            'consent_token' => $token,
            'anonymous_id' => 'hybrid-anon-' . $i,
            'session_identifier' => 'hybrid-sess-' . $i,
            'properties' => privacyHeatmapPoint(),
        ], trusted: false);

        app(CaptureSignalGeolocation::class)->handle([
            'consent_token' => $token,
            'session_identifier' => 'hybrid-sess-' . $i,
            'latitude' => 3.0738,
            'longitude' => 101.5183,
        ], $property);

        $session = SignalSession::query()->where('tracked_property_id', $property->id)->where('session_identifier', 'hybrid-sess-' . $i)->sole();
        expect($session->consent_id)->not->toBeNull()
            ->and($session->consent_basis)->toBe(ConsentBasis::Consent->value);

        $session->update([
            'resolved_country_code' => 'MY',
            'resolved_country_name' => 'Malaysia',
            'resolved_state' => 'Selangor',
            'resolved_city' => 'Shah Alam',
            'resolved_postcode' => '40000',
            'resolved_formatted_address' => 'SA',
            'reverse_geocode_provider' => 'test-geocoder',
            'reverse_geocoded_at' => CarbonImmutable::now(),
        ]);
    }

    $heatmapResult = app(HeatmapRead::class)->query(new HeatmapQuery($today, $today, $property->id, '/hybrid', 'v1', HeatmapViewport::Desktop));

    $geoRows = app(AnalyticsRead::class)->query(new AnalyticsQuery(
        from: $today,
        until: $today,
        propertyId: $property->id,
        dimensions: ['city'],
    ))['rows'];

    expect($heatmapResult->status)->toBe(HeatmapResultStatus::Ready)
        ->and($heatmapResult->bins)->toHaveCount(1)
        ->and($heatmapResult->bins[0]->clicks)->toBe(5)
        ->and($heatmapResult->bins[0]->actors)->toBe(5)
        ->and($geoRows)->toBe([['dimensions' => ['city' => 'Shah Alam'], 'value' => '5']]);

    $manage->grant($property->id, 'hybrid-subject-1', [SignalPurpose::Analytics], CarbonImmutable::now()->addDays(20));

    $updatedSession = SignalSession::query()->where('tracked_property_id', $property->id)->where('session_identifier', 'hybrid-sess-1')->sole();
    $updatedHeatmap = SignalEvent::query()->where('tracked_property_id', $property->id)->where('consent_id', $updatedSession->consent_id)->where('event_name', 'custom.engagement.heatmap.point')->sole();
    $updatedPageView = SignalEvent::query()->where('tracked_property_id', $property->id)->where('consent_id', $updatedSession->consent_id)->where('event_name', 'page_view')->sole();
    $updatedIdentity = SignalIdentity::query()->where('tracked_property_id', $property->id)->where('consent_id', $updatedSession->consent_id)->sole();

    expect($updatedSession->latitude)->toEqualWithDelta(3.0738, 0.0001)
        ->and($updatedSession->resolved_city)->toBe('Shah Alam')
        ->and($updatedSession->utm_source)->toBe('newsletter')
        ->and($updatedPageView->source)->toBe('newsletter')
        ->and($updatedHeatmap->properties)->toMatchArray(['page_version' => 'v1', 'viewport_bucket' => 'desktop', 'x_bp' => 5000, 'y_bp' => 5000])
        ->and($updatedIdentity->external_id)->toBe('hybrid-ext-1');
});

it('fails closed to all purposes when browser signal suppressed purpose lists are not arrays', function (): void {
    config()->set('signals.features.privacy.browser_signals.gpc_suppressed_purposes', 'marketing');
    config()->set('signals.features.privacy.browser_signals.dnt_suppressed_purposes', true);

    $posture = app(PrivacyPostureRead::class)->current();

    expect($posture->gpcSuppressedPurposes)->toBe(SignalPurpose::values())
        ->and($posture->dntSuppressedPurposes)->toBe(SignalPurpose::values())
        ->and($posture->errors)->toHaveCount(2);
});

it('passes current HTTP request context to custom PrivacyPolicyResolver during consent mutations', function (): void {
    $property = privacyProperty('request-aware-resolver');

    app()->bind(PrivacyPolicyResolver::class, static fn (): PrivacyPolicyResolver => new class implements PrivacyPolicyResolver
    {
        public function resolve(PrivacyEvaluationContext $context): ResolvedPrivacyPolicy
        {
            $version = $context->host === 'eu.example.test' ? 'eu-v2' : 'global-v1';
            $policies = array_fill_keys(SignalPurpose::values(), PurposePolicy::Required);

            return new ResolvedPrivacyPolicy(
                policies: $policies,
                basePolicies: $policies,
                policyVersion: $version,
                profile: 'regional',
                gpcActive: $context->gpcActive,
                dntActive: $context->dntActive,
                gpcApplied: false,
                dntApplied: false,
                gpcMode: 'ignore',
                dntMode: 'ignore',
            );
        }
    });

    app()->instance('request', Request::create('https://eu.example.test/signals/privacy', 'POST'));

    $manage = app(ManageSignalConsent::class);
    $manage->grant(
        $property->id,
        'eu-subject',
        [SignalPurpose::Analytics],
        CarbonImmutable::now()->addDays(5),
        new ConsentDecisionContext(policyVersion: 'eu-v2', method: 'banner'),
    );

    $consent = SignalConsent::query()->where('tracked_property_id', $property->id)->sole();
    expect($consent->policy_version)->toBe('eu-v2');
});
