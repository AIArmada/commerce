<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\AggregateDailyMetrics;
use AIArmada\Signals\Features\Reporting\Api\DashboardRead;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

it('builds dashboard metrics and respects owner scoping', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Storefront A',
        'slug' => 'storefront-a',
        'write_key' => 'write-key-a',
        'domain' => 'a.test',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Storefront B',
        'slug' => 'storefront-b',
        'write_key' => 'write-key-b',
        'domain' => 'b.test',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $identityA = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'customer-a',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);
    $identityA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $identityB = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'external_id' => 'customer-b',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);
    $identityB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $sessionA = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA->id,
        'session_identifier' => 'session-a',
        'started_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
        'duration_milliseconds' => 180000,
    ]);
    $sessionA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $sessionB = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_identity_id' => $identityB->id,
        'session_identifier' => 'session-b',
        'started_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
        'duration_milliseconds' => 120000,
    ]);
    $sessionB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $pageView = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA->id,
        'signal_identity_id' => $identityA->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:05:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/products',
    ]);
    $pageView->assignOwner($ownerA)->save();

    $conversion = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA->id,
        'signal_identity_id' => $identityA->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:10:00'),
        'event_name' => 'purchase_completed',
        'event_category' => 'conversion',
        'revenue_minor' => 129900,
    ]);
    $conversion->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $otherOwnerEvent = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_session_id' => $sessionB->id,
        'signal_identity_id' => $identityB->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 10:10:00'),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
    ]);
    $otherOwnerEvent->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::parse('2026-03-10'), $propertyA->id);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    app(AggregateDailyMetrics::class)->aggregateForDate(CarbonImmutable::parse('2026-03-10'), $propertyB->id);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $ruleA = SignalAlertRule::query()->create([
        'tracked_property_id' => $propertyA->id,
        'name' => 'Revenue spike',
        'slug' => 'revenue-spike',
        'metric_key' => 'revenue_minor',
        'operator' => 'gte',
        'threshold' => 1000,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 15,
        'severity' => 'critical',
        'priority' => 90,
        'is_active' => true,
    ]);
    $ruleA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $ruleB = SignalAlertRule::query()->create([
        'tracked_property_id' => $propertyB->id,
        'name' => 'Other owner rule',
        'slug' => 'other-owner-rule',
        'metric_key' => 'events',
        'operator' => 'gte',
        'threshold' => 10,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 15,
        'severity' => 'warning',
        'priority' => 50,
        'is_active' => true,
    ]);
    $ruleB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $logA = new SignalAlertLog;
    $logA->forceFill([
        'signal_alert_rule_id' => $ruleA->id,
        'tracked_property_id' => $propertyA->id,
        'metric_key' => 'revenue_minor',
        'operator' => 'gte',
        'metric_value' => 129900,
        'threshold_value' => 1000,
        'severity' => 'critical',
        'title' => 'Revenue threshold reached',
        'message' => 'Revenue exceeded the configured threshold.',
        'created_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
        'updated_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
    ]);
    $logA->save();
    $logA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $logB = new SignalAlertLog;
    $logB->forceFill([
        'signal_alert_rule_id' => $ruleB->id,
        'tracked_property_id' => $propertyB->id,
        'metric_key' => 'events',
        'operator' => 'gte',
        'metric_value' => 20,
        'threshold_value' => 10,
        'severity' => 'warning',
        'title' => 'Other owner alert',
        'message' => 'This alert belongs to another owner.',
        'created_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
        'updated_at' => CarbonImmutable::parse('2026-03-10 11:00:00'),
    ]);
    $logB->save();
    $logB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $service = app(DashboardRead::class);

    expect(fn (): array => $service->summary($propertyB->id))->toThrow(ModelNotFoundException::class);
    expect(fn (): array => $service->trend($propertyB->id))->toThrow(ModelNotFoundException::class);

    $summary = $service->summary(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    );

    expect($summary['tracked_properties'])->toBe(1)
        ->and($summary['active_alert_rules'])->toBe(1)
        ->and($summary['unread_alerts'])->toBe(1)
        ->and($summary['identities'])->toBe(1)
        ->and($summary['sessions'])->toBe(1)
        ->and($summary['events'])->toBe(2)
        ->and($summary['conversions'])->toBe(1)
        ->and($summary['revenue'])->toBe(['MYR' => 129900]);

    $trend = $service->trend(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    );

    expect($trend)->toHaveCount(1)
        ->and($trend[0]['events'])->toBe(2)
        ->and($trend[0]['conversions'])->toBe(1)
        ->and($trend[0]['revenue'])->toBe(['MYR' => 129900]);
});

it('requires an owner context or explicit global context for dashboard metrics', function (): void {
    app()->forgetInstance(OwnerResolverInterface::class);

    $property = OwnerContext::withOwner(null, function (): TrackedProperty {
        return TrackedProperty::query()->create([
            'name' => 'Global Property',
            'slug' => 'global-property',
            'write_key' => 'global-key',
            'domain' => 'global.test',
        ]);
    });

    OwnerContext::withOwner(null, function () use ($property): void {
        SignalDailyMetric::query()->create([
            'tracked_property_id' => $property->id,
            'date' => '2026-03-10',
            'unique_identities' => 3,
            'sessions' => 5,
            'bounced_sessions' => 1,
            'page_views' => 12,
            'events' => 14,
            'conversions' => 2,
            'revenue_minor' => 2500,
        ]);
    });

    $service = app(DashboardRead::class);

    expect(fn (): array => $service->summary(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    ))->toThrow(NoCurrentOwnerException::class);

    expect(fn (): array => $service->trend(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    ))->toThrow(NoCurrentOwnerException::class);

    $summary = OwnerContext::withOwner(null, fn (): array => $service->summary(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    ));

    $trend = OwnerContext::withOwner(null, fn (): array => $service->trend(
        null,
        CarbonImmutable::parse('2026-03-10 00:00:00'),
        CarbonImmutable::parse('2026-03-10 23:59:59'),
    ));

    expect($summary['tracked_properties'])->toBe(1)
        ->and($summary['sessions'])->toBe(5)
        ->and($summary['events'])->toBe(14)
        ->and($summary['conversions'])->toBe(2)
        ->and($summary['revenue'])->toBe(['MYR' => 2500])
        ->and($trend)->toHaveCount(1)
        ->and($trend[0]['events'])->toBe(14)
        ->and($trend[0]['conversions'])->toBe(2)
        ->and($trend[0]['revenue'])->toBe(['MYR' => 2500]);
});

it('reads additive dashboard totals and trends from daily rollups', function (): void {
    /** @var User $owner */
    $owner = User::query()->firstOrFail();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    $property = TrackedProperty::query()->create([
        'name' => 'Rollup Property',
        'slug' => 'rollup-property',
        'write_key' => 'rollup-key',
        'domain' => 'rollup.test',
    ]);

    SignalDailyMetric::query()->create([
        'tracked_property_id' => $property->id,
        'date' => '2026-03-10',
        'unique_identities' => 3,
        'unique_visitors' => 4,
        'converted_visitors' => 2,
        'active_duration_milliseconds' => 12000,
        'refunded_minor' => 3000,
        'sessions' => 5,
        'bounced_sessions' => 1,
        'page_views' => 12,
        'screen_views' => 2,
        'events' => 14,
        'conversions' => 2,
        'revenue_minor' => 2500,
    ]);

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'occurred_at' => CarbonImmutable::parse('2026-03-10 12:00:00'),
        'event_name' => 'raw_event_not_in_rollup',
        'event_category' => 'conversion',
        'revenue_minor' => 999999,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $service = app(DashboardRead::class);
        $summary = $service->summary(
            null,
            CarbonImmutable::parse('2026-03-10 00:00:00'),
            CarbonImmutable::parse('2026-03-10 23:59:59'),
        );
        $trend = $service->trend(
            null,
            CarbonImmutable::parse('2026-03-10 00:00:00'),
            CarbonImmutable::parse('2026-03-10 23:59:59'),
        );
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $sql = collect($queries)
        ->pluck('query')
        ->map(static fn (string $query): string => mb_strtolower($query))
        ->implode("\n");

    expect($summary['events'])->toBe(14)
        ->and($summary['sessions'])->toBe(5)
        ->and($summary['bounced_sessions'])->toBe(1)
        ->and($summary['page_views'])->toBe(12)
        ->and($summary['screen_views'])->toBe(2)
        ->and($summary['conversions'])->toBe(2)
        ->and($summary['revenue'])->toBe(['MYR' => 2500])
        ->and($trend)->toHaveCount(1)
        ->and($trend[0]['events'])->toBe(14)
        ->and($trend[0]['sessions'])->toBe(5)
        ->and($trend[0]['bounced_sessions'])->toBe(1)
        ->and($trend[0]['page_views'])->toBe(12)
        ->and($trend[0]['screen_views'])->toBe(2)
        ->and($trend[0]['visitors'])->toBe(4)
        ->and($summary['identities'])->toBe(3)
        ->and($summary['visitors'])->toBe(4)
        ->and($summary['converted_visitors'])->toBe(2)
        ->and($summary['conversion_rate'])->toBe(50.0)
        ->and($summary['engaged_sessions'])->toBe(4)
        ->and($summary['bounce_rate'])->toBe(20.0)
        ->and($summary['engagement_rate'])->toBe(80.0)
        ->and($summary['active_duration_milliseconds'])->toBe(12000)
        ->and($summary['refunded'])->toBe(['MYR' => 3000])
        ->and($summary['net_revenue'])->toBe(['MYR' => -500])
        ->and($trend[0]['conversion_rate'])->toBe(50.0)
        ->and($trend[0]['net_revenue'])->toBe(['MYR' => -500])
        ->and($sql)->toContain('signal_daily_metrics')
        ->and(collect($queries)->filter(static fn (array $query): bool => str_contains(mb_strtolower($query['query']), 'signal_events'))->count())->toBe(0);
});

it('counts historical identified activity once even when the identity returns later', function (): void {
    $property = TrackedProperty::query()->create([
        'name' => 'Historical Identity Property',
        'slug' => 'historical-identity-property',
        'write_key' => 'historical-identity-key',
    ]);

    $returning = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'returning',
        'last_seen_at' => CarbonImmutable::parse('2026-03-15 10:00:00'),
    ]);
    $identifyOnly = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'external_id' => 'identify-only',
        'last_seen_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);

    foreach (['2026-03-10 10:00:00', '2026-03-11 10:00:00', '2026-03-15 10:00:00'] as $date) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_identity_id' => $returning->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => CarbonImmutable::parse($date),
        ]);
    }

    expect($identifyOnly->exists)->toBeTrue();

    app(AggregateDailyMetrics::class)->aggregateRange(
        CarbonImmutable::parse('2026-03-10'),
        CarbonImmutable::parse('2026-03-15'),
    );

    $report = app(DashboardRead::class)->summary(
        $property->id,
        CarbonImmutable::parse('2026-03-10'),
        CarbonImmutable::parse('2026-03-11'),
    );

    expect($report['identities'])->toBe(1)
        ->and($report['visitors'])->toBe(1);

    $anonymousSession = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'session_identifier' => 'anonymous-returning',
        'started_at' => CarbonImmutable::parse('2026-03-10 10:00:00'),
    ]);

    foreach (['2026-03-10 11:00:00', '2026-03-11 11:00:00'] as $date) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'signal_session_id' => $anonymousSession->id,
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'occurred_at' => CarbonImmutable::parse($date),
        ]);
    }

    SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'occurred_at' => CarbonImmutable::parse('2026-03-10 12:00:00'),
    ]);

    app(AggregateDailyMetrics::class)->aggregateRange(
        CarbonImmutable::parse('2026-03-10'),
        CarbonImmutable::parse('2026-03-11'),
    );

    $report = app(DashboardRead::class)->summary(
        $property->id,
        CarbonImmutable::parse('2026-03-10'),
        CarbonImmutable::parse('2026-03-11'),
    );

    expect($report['identities'])->toBe(1)
        ->and($report['visitors'])->toBe(3);
});
