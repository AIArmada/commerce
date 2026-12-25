<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\CohortSuppressionScope;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapQuery;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapRead;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapResultStatus;
use AIArmada\Signals\Features\Ingestion\Api\HeatmapViewport;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Extensions\AcquisitionReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\ContentPerformanceReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\DevicesReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\JourneyReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\PageViewReportService;
use AIArmada\Signals\Features\Ingestion\Extensions\RetentionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

uses(SignalsTestCase::class);

function cohortProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Cohort ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

function cohortHeatmapPoint(): array
{
    return [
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
    ];
}

it('collapses rotating anonymous_ids under one consented actor for heatmap suppression', function (): void {
    config()->set('signals.integrations.browser.heatmaps.enabled', true);
    config()->set('signals.features.privacy.purposes.analytics', 'required');
    config()->set('signals.features.privacy.purposes.experience_recording', 'required');
    config()->set('signals.reporting.privacy.min_cohort_size', 5);
    config()->set('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::Sensitive->value);

    $property = cohortProperty('cohort-heatmap');
    config()->set('signals.integrations.browser.heatmaps.pages', [[
        'property' => $property->slug,
        'origin' => 'https://storefront.example',
        'path' => '/',
        'page_version' => 'v1',
    ]]);
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $token = $manage->grant($property->id, 'single-subject', ['analytics', 'experience_recording'], CarbonImmutable::now()->addDay());

    for ($i = 0; $i < 6; $i++) {
        $ingest->handle($property, [
            'event_name' => 'custom.engagement.heatmap.point',
            'event_category' => 'engagement',
            'consent_token' => $token,
            'anonymous_id' => 'rot-' . $i,
            'path' => '/',
            'properties' => cohortHeatmapPoint(),
        ], trusted: false);
    }

    $today = CarbonImmutable::now('UTC')->toDateString();
    $query = new HeatmapQuery($today, $today, $property->id, '/', 'v1', HeatmapViewport::Desktop);

    $suppressed = app(HeatmapRead::class)->query($query);
    expect($suppressed->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($suppressed->bins)->toBe([]);

    config()->set('signals.reporting.privacy.min_cohort_size', 0);
    $stillSuppressed = app(HeatmapRead::class)->query($query);
    expect($stillSuppressed->status)->toBe(HeatmapResultStatus::Suppressed)
        ->and($stillSuppressed->bins)->toBe([])
        ->and(implode(' ', app(PrivacyPostureRead::class)->current($property->id)->warnings))->toContain('suppression is disabled');
});

it('enforces exports and all_breakdowns suppression scopes across ReadAnalytics and report services', function (): void {
    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = cohortProperty('cohort-scopes');
    $ingest = app(IngestSignalEvent::class);

    for ($i = 0; $i < 3; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/small',
            'session_identifier' => 'sess-small-' . $i,
            'device_type' => 'mobile',
        ], trusted: false);
    }

    for ($i = 0; $i < 5; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/large',
            'session_identifier' => 'sess-large-' . $i,
            'device_type' => 'desktop',
        ], trusted: false);
    }

    $today = CarbonImmutable::now('UTC')->toDateString();
    $query = new AnalyticsQuery(
        propertyId: $property->id,
        from: $today,
        until: $today,
        metric: 'count',
        dimensions: ['path'],
    );

    config()->set('signals.reporting.privacy.min_cohort_size', 5);
    config()->set('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::Exports->value);

    expect(app(AnalyticsRead::class)->query($query)['rows'])->toHaveCount(2);
    $exported = app(AnalyticsRead::class)->queryForExport($query)['rows'];
    expect($exported)->toHaveCount(1)
        ->and($exported[0]['dimensions']['path'])->toBe('/large');

    config()->set('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::AllBreakdowns->value);

    $read = app(AnalyticsRead::class)->query($query)['rows'];
    expect($read)->toHaveCount(1)
        ->and($read[0]['dimensions']['path'])->toBe('/large');

    $pageViews = app(PageViewReportService::class)->getTableQuery(null, $property->id, CarbonImmutable::parse($today), CarbonImmutable::parse($today))->get();
    expect($pageViews)->toHaveCount(1)
        ->and($pageViews->first()->page_path)->toBe('/large');

    $devices = app(DevicesReportService::class)->getDeviceTypeQuery($property->id, $today, $today)->get();
    expect($devices)->toHaveCount(1)
        ->and($devices->first()->device_type)->toBe('desktop');
});

it('enforces all_breakdowns cohort suppression across Acquisition, ContentPerformance, Journey, and Retention report services', function (): void {
    config()->set('signals.features.privacy.purposes.analytics', 'required');
    config()->set('signals.features.privacy.purposes.marketing', 'required');
    config()->set('signals.defaults.primary_outcome_event_name', 'order.paid');
    config()->set('signals.reporting.privacy.min_cohort_size', 5);
    config()->set('signals.reporting.privacy.suppression_scope', CohortSuppressionScope::AllBreakdowns->value);
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);

    $property = cohortProperty('cohort-all-reports');
    $manage = app(ManageSignalConsent::class);
    $ingest = app(IngestSignalEvent::class);
    $cohortDate = CarbonImmutable::now('UTC')->subDays(10)->toDateString();
    $occurredAt = CarbonImmutable::parse($cohortDate, 'UTC')->setTime(12, 0)->toIso8601String();
    $today = CarbonImmutable::now('UTC')->toDateString();

    $smallToken = $manage->grant($property->id, 'single-retention-actor', ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
    for ($i = 0; $i < 6; $i++) {
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/small-group',
            'utm_source' => 'small-src',
            'consent_token' => $smallToken,
            'anonymous_id' => 'same-actor-id-' . $i,
            'session_identifier' => 'small-sess-' . $i,
            'occurred_at' => $occurredAt,
        ], trusted: false);
    }

    $smallConsentId = SignalEvent::query()->where('tracked_property_id', $property->id)->where('path', '/small-group')->value('consent_id');
    expect(SignalIdentity::query()->where('tracked_property_id', $property->id)->where('consent_id', $smallConsentId)->count())->toBe(6);

    $ingest->handle($property, [
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'path' => '/small-group',
        'consent_token' => $smallToken,
        'anonymous_id' => 'same-actor-id-0',
        'session_identifier' => 'small-sess-0',
        'occurred_at' => CarbonImmutable::parse($cohortDate, 'UTC')->setTime(13, 0)->toIso8601String(),
    ], trusted: true);

    $largeDate = CarbonImmutable::now('UTC')->subDays(9)->toDateString();
    $largeOccurredAt = CarbonImmutable::parse($largeDate, 'UTC')->setTime(12, 0)->toIso8601String();

    for ($i = 0; $i < 5; $i++) {
        $token = $manage->grant($property->id, 'large-actor-' . $i, ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
        $ingest->handle($property, [
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'path' => '/large-group',
            'utm_source' => 'large-src',
            'consent_token' => $token,
            'anonymous_id' => 'large-anon-' . $i,
            'session_identifier' => 'large-sess-' . $i,
            'occurred_at' => $largeOccurredAt,
        ], trusted: false);

        $ingest->handle($property, [
            'event_name' => 'order.paid',
            'event_category' => 'conversion',
            'path' => '/large-group',
            'consent_token' => $token,
            'anonymous_id' => 'large-anon-' . $i,
            'session_identifier' => 'large-sess-' . $i,
            'occurred_at' => CarbonImmutable::parse($largeDate, 'UTC')->setTime(13, 0)->toIso8601String(),
        ], trusted: true);
    }

    $acqEvent = app(AcquisitionReportService::class)->getTableQuery($property->id, $cohortDate, $today, null, 'event')->get();
    expect($acqEvent)->toHaveCount(1)
        ->and($acqEvent->first()->acquisition_source)->toBe('large-src');

    $acqAttributed = app(AcquisitionReportService::class)->getTableQuery($property->id, $cohortDate, $today, null, 'first_touch')->get();
    expect($acqAttributed)->toHaveCount(1)
        ->and($acqAttributed->first()->acquisition_source)->toBe('large-src');

    $content = app(ContentPerformanceReportService::class)->getTableQuery($property->id, $cohortDate, $today)->get();
    expect($content)->toHaveCount(1)
        ->and($content->first()->content_path)->toBe('/large-group');

    $journey = app(JourneyReportService::class)->getTableQuery($property->id, $cohortDate, $today)->get();
    expect($journey)->toHaveCount(1)
        ->and($journey->first()->journey_entry_path)->toBe('/large-group');

    $retention = app(RetentionReportService::class)->rows($property->id, $cohortDate, $today);
    expect($retention)->toHaveCount(1)
        ->and($retention[0]['cohort_date'])->toBe($largeDate)
        ->and($retention[0]['cohort_size'])->toBe(5);
});
