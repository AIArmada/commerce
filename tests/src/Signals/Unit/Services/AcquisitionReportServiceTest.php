<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Ingestion\Extensions\AcquisitionReportService;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Support\SavedSignalReportDefinition;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('builds an owner-safe acquisition report', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Acquisition Owner A',
        'email' => 'acquisition-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Acquisition Owner B',
        'email' => 'acquisition-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Owner A Acquisition Property',
        'slug' => 'owner-a-acquisition-property',
        'write_key' => 'owner-a-acquisition-key',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Owner B Acquisition Property',
        'slug' => 'owner-b-acquisition-property',
        'write_key' => 'owner-b-acquisition-key',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $identityA1 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'acquisition-a-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:00:00'),
    ]);
    $identityA1->assignOwner($ownerA)->save();

    $identityA2 = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'acquisition-a-2',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);
    $identityA2->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $identityB = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'external_id' => 'acquisition-b-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
    ]);
    $identityB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $pageViewA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'source' => 'google',
        'medium' => 'cpc',
        'campaign' => 'spring-sale',
        'content' => 'hero-banner',
        'term' => 'running shoes',
        'referrer' => 'https://google.com',
    ]);
    $pageViewA1->assignOwner($ownerA)->save();

    $conversionA1 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA1->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:15:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'source' => 'google',
        'medium' => 'cpc',
        'campaign' => 'spring-sale',
        'content' => 'hero-banner',
        'term' => 'running shoes',
        'referrer' => 'https://google.com',
        'revenue_minor' => 15000,
    ]);
    $conversionA1->assignOwner($ownerA)->save();

    $directPageViewA2 = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA2->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'content' => 'direct-nav',
    ]);
    $directPageViewA2->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $pageViewB = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_identity_id' => $identityB->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 11:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'source' => 'newsletter',
        'medium' => 'email',
        'campaign' => 'launch',
        'content' => 'launch-email',
        'term' => 'vip list',
    ]);
    $pageViewB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $service = app(AcquisitionReportService::class);
    $summary = $service->summary($propertyA->id, '2026-03-10', '2026-03-10');
    $row = $service->getTableQuery($propertyA->id, '2026-03-10', '2026-03-10')
        ->where('source', 'google')
        ->first();

    expect($summary['attributed_events'])->toBe(3)
        ->and($summary['visitors'])->toBe(2)
        ->and($summary['conversions'])->toBe(1)
        ->and($summary['revenue_minor'])->toBe(15000)
        ->and($summary['campaigns'])->toBe(1)
        ->and($row)->not()->toBeNull()
        ->and($row?->tracked_property_id)->toBe($propertyA->id)
        ->and($row?->acquisition_source)->toBe('google')
        ->and($row?->acquisition_medium)->toBe('cpc')
        ->and($row?->acquisition_campaign)->toBe('spring-sale')
        ->and($row?->acquisition_content)->toBe('hero-banner')
        ->and($row?->acquisition_term)->toBe('running shoes')
        ->and((int) ($row?->events ?? 0))->toBe(2)
        ->and((int) ($row?->visitors ?? 0))->toBe(1)
        ->and((int) ($row?->conversions ?? 0))->toBe(1)
        ->and((int) ($row?->revenue_minor ?? 0))->toBe(15000)
        ->and(app(TelemetryRead::class)->propertyOptions())
        ->toBe([$propertyA->id => 'Owner A Acquisition Property']);
});

it('supports first touch and last touch acquisition attribution from saved reports', function (): void {
    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Attribution Owner',
        'email' => 'attribution-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Attribution Property',
        'slug' => 'attribution-property',
        'write_key' => 'attribution-key',
    ]);

    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'attribution-visitor-1',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:00:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'source' => 'google',
        'medium' => 'cpc',
        'campaign' => 'launch',
        'content' => 'hero',
        'term' => 'analytics',
        'referrer' => 'https://google.com',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:10:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'source' => 'newsletter',
        'medium' => 'email',
        'campaign' => 'nurture',
        'content' => 'cta',
        'term' => 'vip',
        'referrer' => 'https://mail.example.test',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:15:00'),
        'event_name' => 'order.paid',
        'event_category' => 'conversion',
        'source' => 'newsletter',
        'medium' => 'email',
        'campaign' => 'nurture',
        'content' => 'cta',
        'term' => 'vip',
        'referrer' => 'https://mail.example.test',
        'revenue_minor' => 4200,
    ]);

    $firstTouchReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'First Touch Acquisition',
        'slug' => 'first-touch-acquisition',
        'report_type' => 'acquisition',
        'settings' => [
            'attribution_model' => SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH,
            'conversion_event_name' => 'order.paid',
        ],
    ]);

    $lastTouchReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Last Touch Acquisition',
        'slug' => 'last-touch-acquisition',
        'report_type' => 'acquisition',
        'settings' => [
            'attribution_model' => SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH,
            'conversion_event_name' => 'order.paid',
        ],
    ]);

    $service = app(AcquisitionReportService::class);

    $firstTouchSummary = $service->summary(savedReportId: $firstTouchReport->id, from: '2026-03-10', until: '2026-03-10');
    $firstTouchRow = $service->getTableQuery(savedReportId: $firstTouchReport->id, from: '2026-03-10', until: '2026-03-10')->first();

    $lastTouchSummary = $service->summary(savedReportId: $lastTouchReport->id, from: '2026-03-10', until: '2026-03-10');
    $lastTouchRow = $service->getTableQuery(savedReportId: $lastTouchReport->id, from: '2026-03-10', until: '2026-03-10')->first();

    expect($firstTouchSummary['attributed_events'])->toBe(1)
        ->and($firstTouchSummary['conversions'])->toBe(1)
        ->and($firstTouchSummary['campaigns'])->toBe(1)
        ->and($firstTouchSummary['revenue_minor'])->toBe(4200)
        ->and($firstTouchRow)->not()->toBeNull()
        ->and($firstTouchRow?->acquisition_source)->toBe('google')
        ->and($firstTouchRow?->acquisition_medium)->toBe('cpc')
        ->and($firstTouchRow?->acquisition_campaign)->toBe('launch')
        ->and($lastTouchSummary['attributed_events'])->toBe(1)
        ->and($lastTouchSummary['conversions'])->toBe(1)
        ->and($lastTouchSummary['campaigns'])->toBe(1)
        ->and($lastTouchSummary['revenue_minor'])->toBe(4200)
        ->and($lastTouchRow)->not()->toBeNull()
        ->and($lastTouchRow?->acquisition_source)->toBe('newsletter')
        ->and($lastTouchRow?->acquisition_medium)->toBe('email')
        ->and($lastTouchRow?->acquisition_campaign)->toBe('nurture')
        ->and(app(ReportConfiguration::class)->savedReportOptions('acquisition'))
        ->toBe([
            $firstTouchReport->id => 'First Touch Acquisition',
            $lastTouchReport->id => 'Last Touch Acquisition',
        ]);
});

it('uses the configured primary outcome event when acquisition settings omit one', function (): void {
    config()->set('signals.defaults.primary_outcome_event_name', 'registration.completed');

    /** @var User $owner */
    $owner = User::query()->create([
        'name' => 'Primary Outcome Owner',
        'email' => 'primary-outcome-owner@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Primary Outcome Property',
        'slug' => 'primary-outcome-property',
        'write_key' => 'primary-outcome-key',
    ]);

    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'primary-outcome-visitor',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:00:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'source' => 'community',
        'medium' => 'referral',
        'campaign' => 'launch',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:15:00'),
        'event_name' => 'registration.completed',
        'event_category' => 'conversion',
        'source' => 'community',
        'medium' => 'referral',
        'campaign' => 'launch',
    ]);

    $savedReport = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Primary Outcome Acquisition',
        'slug' => 'primary-outcome-acquisition',
        'report_type' => 'acquisition',
        'settings' => [
            'attribution_model' => SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH,
        ],
    ]);

    $summary = app(AcquisitionReportService::class)->summary(
        savedReportId: $savedReport->id,
        from: '2026-03-10',
        until: '2026-03-10',
    );

    expect($summary['attributed_events'])->toBe(1)
        ->and($summary['conversions'])->toBe(1)
        ->and($summary['campaigns'])->toBe(1);
});

it('searches the attributed campaign for first and last touch models', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Attribution Search Property',
        'slug' => 'attribution-search-property',
        'write_key' => 'attribution-search-key',
    ]);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'attribution-search-identity',
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:00:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'campaign' => 'first-campaign',
    ]);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:20:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'campaign' => 'last-campaign',
    ]);
    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'signal_identity_id' => $identity->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 09:30:00'),
        'event_name' => 'conversion.completed',
        'event_category' => 'conversion',
        'source' => 'community',
        'medium' => 'referral',
    ]);

    $service = app(AcquisitionReportService::class);

    $firstTouch = $service->applyCampaignSearch(
        $service->getTableQuery($property->id, '2026-03-10', '2026-03-10', attributionModel: SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH),
        'first-campaign',
        SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH,
    )->get();

    $lastTouch = $service->applyCampaignSearch(
        $service->getTableQuery($property->id, '2026-03-10', '2026-03-10', attributionModel: SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH),
        'last-campaign',
        SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH,
    )->get();

    expect($firstTouch)->toHaveCount(1)
        ->and($firstTouch->first()?->acquisition_campaign)->toBe('first-campaign')
        ->and($lastTouch)->toHaveCount(1)
        ->and($lastTouch->first()?->acquisition_campaign)->toBe('last-campaign');
});

it('attributes to a coherent historical touch without borrowing dimensions from other events', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Historical Touch Property',
        'slug' => 'historical-touch-property',
        'write_key' => 'historical-touch-key',
    ]);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'historical-touch-visitor',
    ]);

    foreach ([
        ['occurred_at' => '2026-03-09 07:00:00', 'event_name' => 'custom.engagement.heatmap_scroll', 'source' => 'private-observation'],
        ['occurred_at' => '2026-03-09 08:00:00', 'event_name' => 'page_view', 'source' => 'first-source'],
        ['occurred_at' => '2026-03-09 09:00:00', 'event_name' => 'page_view', 'campaign' => 'first-campaign'],
        ['occurred_at' => '2026-03-10 08:00:00', 'event_name' => 'page_view', 'source' => 'last-source'],
        ['occurred_at' => '2026-03-10 08:30:00', 'event_name' => 'custom.engagement.heatmap_click', 'source' => 'private-observation'],
        ['occurred_at' => '2026-03-10 09:00:00', 'event_name' => 'conversion.completed', 'medium' => 'conversion-medium'],
        ['occurred_at' => '2026-03-10 10:00:00', 'event_name' => 'page_view', 'campaign' => 'future-campaign'],
    ] as $attributes) {
        SignalEvent::query()->create($attributes + [
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'signal_identity_id' => $identity->id,
            'event_category' => $attributes['event_name'] === 'conversion.completed' ? 'conversion' : 'page_view',
        ]);
    }

    $service = app(AcquisitionReportService::class);
    $first = $service->getTableQuery($property->id, '2026-03-10', '2026-03-10', attributionModel: SavedSignalReportDefinition::ATTRIBUTION_MODEL_FIRST_TOUCH)->firstOrFail();
    $last = $service->getTableQuery($property->id, '2026-03-10', '2026-03-10', attributionModel: SavedSignalReportDefinition::ATTRIBUTION_MODEL_LAST_TOUCH)->firstOrFail();

    expect($first->acquisition_source)->toBe('first-source')
        ->and($first->acquisition_campaign)->toBe('(none)')
        ->and($first->acquisition_medium)->toBe('direct')
        ->and($last->acquisition_source)->toBe('last-source')
        ->and($last->acquisition_campaign)->toBe('(none)')
        ->and($last->acquisition_medium)->toBe('direct');
});

it('includes direct conversions and bounds eligible touches to the configured lookback', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Bounded attribution', 'slug' => 'bounded-attribution']);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'bounded-visitor']);

    foreach ([
        ['occurred_at' => '2026-03-01 08:00:00', 'event_name' => 'page_view', 'source' => 'expired'],
        ['occurred_at' => '2026-03-10 08:00:00', 'event_name' => 'page_view', 'source' => 'newsletter', 'medium' => 'email'],
        ['occurred_at' => '2026-03-10 09:00:00', 'event_name' => 'page_view'],
        ['occurred_at' => '2026-03-10 10:00:00', 'event_name' => 'conversion.completed', 'revenue_minor' => 1234],
        ['occurred_at' => '2026-03-10 11:00:00', 'event_name' => 'page_view', 'source' => 'future'],
    ] as $attributes) {
        SignalEvent::query()->create($attributes + [
            'tracked_property_id' => $property->id, 'consent_basis' => 'anonymous', 'signal_identity_id' => $identity->id,
            'event_category' => $attributes['event_name'] === 'conversion.completed' ? 'conversion' : 'page_view',
        ]);
    }

    $saved = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Bounded', 'slug' => 'bounded',
        'report_type' => 'acquisition', 'settings' => ['attribution_model' => 'first_touch', 'lookback_days' => 1],
    ]);
    $service = app(AcquisitionReportService::class);
    $first = $service->getTableQuery(from: '2026-03-10', until: '2026-03-10', savedReportId: $saved->id)->sole();
    $last = $service->getTableQuery(from: '2026-03-10', until: '2026-03-10', attributionModel: 'last_touch', savedReportId: $saved->id)->sole();
    $nonDirect = $service->getTableQuery(from: '2026-03-10', until: '2026-03-10', attributionModel: 'last_non_direct', savedReportId: $saved->id)->sole();

    expect($first->acquisition_source)->toBe('newsletter')
        ->and($last->acquisition_source)->toBe('direct')
        ->and($nonDirect->acquisition_source)->toBe('newsletter')
        ->and((int) $first->revenue_minor)->toBe(1234)
        ->and((int) $last->revenue_minor)->toBe(1234)
        ->and((int) $nonDirect->revenue_minor)->toBe(1234);
});

it('allocates weighted conversion and integer revenue credits without multiplying outcomes', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Weighted attribution', 'slug' => 'weighted-attribution', 'currency' => 'MYR']);
    $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $property->id, 'external_id' => 'weighted-visitor']);

    foreach ([
        ['occurred_at' => '2026-03-01 10:00:00', 'event_name' => 'page_view', 'source' => 'first'],
        ['occurred_at' => '2026-03-08 10:00:00', 'event_name' => 'page_view', 'source' => 'middle'],
        ['occurred_at' => '2026-03-15 10:00:00', 'event_name' => 'page_view', 'source' => 'last'],
        ['occurred_at' => '2026-03-15 11:00:00', 'event_name' => 'conversion.completed', 'revenue_minor' => 1001],
    ] as $attributes) {
        SignalEvent::query()->create($attributes + [
            'tracked_property_id' => $property->id,
            'consent_basis' => 'anonymous',
            'signal_identity_id' => $identity->id,
            'event_category' => $attributes['event_name'] === 'conversion.completed' ? 'conversion' : 'page_view',
        ]);
    }

    $service = app(AcquisitionReportService::class);

    foreach (['linear', 'time_decay', 'position'] as $model) {
        $rows = $service->getTableQuery($property->id, '2026-03-15', '2026-03-15', attributionModel: $model)->get()->keyBy('acquisition_source');
        $summary = $service->summary($property->id, '2026-03-15', '2026-03-15', attributionModel: $model);
        expect($rows)->toHaveCount(3)
            ->and($summary['attributed_events'])->toBe(1)
            ->and($summary['conversions'])->toBe(1)
            ->and($summary['visitors'])->toBe(1)
            ->and($summary['revenue_minor'])->toBe(1001)
            ->and((int) $rows->sum('revenue_minor'))->toBe(1001)
            ->and(round((float) $rows->sum('conversions'), 6))->toBe(1.0);

        $first = (float) $rows['first']->conversions;
        $middle = (float) $rows['middle']->conversions;
        $last = (float) $rows['last']->conversions;

        if ($model === 'linear') {
            expect($first)->toBe(0.333333)->and($middle)->toBe(0.333334)->and($last)->toBe(0.333333);
        } elseif ($model === 'time_decay') {
            expect($first)->toBeLessThan($middle)->and($middle)->toBeLessThan($last);
        } else {
            expect($first)->toBe(0.4)->and($middle)->toBe(0.2)->and($last)->toBe(0.4);
        }
    }
});
