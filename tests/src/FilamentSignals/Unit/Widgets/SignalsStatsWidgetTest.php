<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Alerts\EntryPoints\Filament\Widgets\PendingSignalAlertsWidget;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SignalsDashboard;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\EventTrendWidget;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Widgets\SignalsStatsWidget;
use AIArmada\FilamentSignals\Features\Reporting\Support\DashboardScope;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertLog;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyActor;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(FilamentSignalsTestCase::class);

function filamentSignals_invokeProtected(object $instance, string $methodName, array $arguments = []): mixed
{
    $method = new ReflectionMethod($instance, $methodName);

    return $method->invokeArgs($instance, $arguments);
}

it('renders stats and chart data for the current owner', function (): void {
    config()->set('filament-signals.resources.labels.outcomes', 'Registrations');
    config()->set('filament-signals.resources.labels.monetary_value', 'Donations');

    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'widgets-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'widgets-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $propertyA = TrackedProperty::query()->create([
        'name' => 'Signals A',
        'slug' => 'signals-a',
        'write_key' => 'widget-key-a',
    ]);
    $propertyA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $propertyB = TrackedProperty::query()->create([
        'name' => 'Signals B',
        'slug' => 'signals-b',
        'write_key' => 'widget-key-b',
    ]);
    $propertyB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $identityA = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'external_id' => 'identity-a',
        'last_seen_at' => CarbonImmutable::now(),
    ]);
    $identityA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $identityB = SignalIdentity::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'external_id' => 'identity-b',
        'last_seen_at' => CarbonImmutable::now(),
    ]);
    $identityB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $sessionA = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_identity_id' => $identityA->id,
        'session_identifier' => 'widget-session-a',
        'started_at' => CarbonImmutable::now(),
    ]);
    $sessionA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $sessionB = SignalSession::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_identity_id' => $identityB->id,
        'session_identifier' => 'widget-session-b',
        'started_at' => CarbonImmutable::now(),
    ]);
    $sessionB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $eventA = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyA->id,
        'signal_session_id' => $sessionA->id,
        'signal_identity_id' => $identityA->id,
        'occurred_at' => CarbonImmutable::now(),
        'event_name' => 'purchase_completed',
        'event_category' => 'conversion',
        'revenue_minor' => 5000,
    ]);
    $eventA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $eventB = SignalEvent::query()->create(['consent_basis' => 'anonymous',
        'tracked_property_id' => $propertyB->id,
        'signal_session_id' => $sessionB->id,
        'signal_identity_id' => $identityB->id,
        'occurred_at' => CarbonImmutable::now(),
        'event_name' => 'page_view',
        'event_category' => 'page_view',
    ]);
    $eventB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $metricA = SignalDailyMetric::query()->create([
        'tracked_property_id' => $propertyA->id,
        'date' => CarbonImmutable::now()->toDateString(),
        'unique_identities' => 1,
        'unique_visitors' => 1,
        'converted_visitors' => 1,
        'sessions' => 1,
        'bounced_sessions' => 0,
        'page_views' => 0,
        'screen_views' => 2,
        'events' => 3,
        'conversions' => 1,
        'revenue_minor' => 5000,
        'refunded_minor' => 1000,
        'active_duration_milliseconds' => 12500,
    ]);
    $metricA->assignOwner($ownerA)->save();

    $actorA = SignalDailyActor::query()->create([
        'tracked_property_id' => $propertyA->id,
        'date' => CarbonImmutable::now()->toDateString(),
        'actor_kind' => 'identity',
        'actor_id' => $identityA->id,
        'converted' => true,
    ]);
    $actorA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $metricB = SignalDailyMetric::query()->create([
        'tracked_property_id' => $propertyB->id,
        'date' => CarbonImmutable::now()->toDateString(),
        'unique_identities' => 1,
        'unique_visitors' => 1,
        'sessions' => 1,
        'bounced_sessions' => 0,
        'page_views' => 1,
        'screen_views' => 4,
        'events' => 5,
        'conversions' => 0,
        'revenue_minor' => 0,
    ]);
    $metricB->assignOwner($ownerB)->save();

    $actorB = SignalDailyActor::query()->create([
        'tracked_property_id' => $propertyB->id,
        'date' => CarbonImmutable::now()->toDateString(),
        'actor_kind' => 'identity',
        'actor_id' => $identityB->id,
        'converted' => false,
    ]);
    $actorB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $ruleA = SignalAlertRule::query()->create([
        'tracked_property_id' => $propertyA->id,
        'name' => 'Critical revenue threshold',
        'slug' => 'critical-revenue-threshold',
        'metric_key' => 'revenue_minor',
        'operator' => 'gte',
        'threshold' => 1000,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 30,
        'severity' => 'critical',
        'priority' => 80,
        'is_active' => true,
    ]);
    $ruleA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $ruleB = SignalAlertRule::query()->create([
        'tracked_property_id' => $propertyB->id,
        'name' => 'Other owner threshold',
        'slug' => 'other-owner-threshold',
        'metric_key' => 'events',
        'operator' => 'gte',
        'threshold' => 5,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 30,
        'severity' => 'warning',
        'priority' => 40,
        'is_active' => true,
    ]);
    $ruleB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $alertA = new SignalAlertLog;
    $alertA->forceFill([
        'signal_alert_rule_id' => $ruleA->id,
        'tracked_property_id' => $propertyA->id,
        'metric_key' => 'revenue_minor',
        'operator' => 'gte',
        'metric_value' => 5000,
        'threshold_value' => 1000,
        'severity' => 'critical',
        'title' => 'Revenue alert',
        'message' => 'Revenue crossed the threshold.',
        'created_at' => CarbonImmutable::now(),
        'updated_at' => CarbonImmutable::now(),
    ]);
    $alertA->save();
    $alertA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $alertB = new SignalAlertLog;
    $alertB->forceFill([
        'signal_alert_rule_id' => $ruleB->id,
        'tracked_property_id' => $propertyB->id,
        'metric_key' => 'events',
        'operator' => 'gte',
        'metric_value' => 8,
        'threshold_value' => 5,
        'severity' => 'warning',
        'title' => 'Other owner alert',
        'message' => 'This should not be visible.',
        'created_at' => CarbonImmutable::now(),
        'updated_at' => CarbonImmutable::now(),
    ]);
    $alertB->save();
    $alertB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $statsWidget = app(SignalsStatsWidget::class);
    $stats = filamentSignals_invokeProtected($statsWidget, 'getStats');

    $values = collect($stats)->mapWithKeys(fn ($stat): array => [$stat->getLabel() => $stat->getValue()]);

    expect($stats)->toHaveCount(17)
        ->and($values['Tracked Properties'])->toBe('1')
        ->and($values['Active Alert Rules'])->toBe('1')
        ->and($values['Unread Alerts'])->toBe('1')
        ->and($values['Identities'])->toBe('1')
        ->and($values['Visitors'])->toBe('1')
        ->and($values['Page Views'])->toBe('0')
        ->and($values['Screen Views'])->toBe('2')
        ->and($values['Bounced Sessions'])->toBe('0')
        ->and($values['Registrations'])->toBe('1')
        ->and($values['Donations'])->toBe('MYR 50.00')
        ->and($values['Refunds'])->toBe('MYR 10.00')
        ->and($values['Net Donations'])->toBe('MYR 40.00')
        ->and($values['Engaged Sessions'])->toBe('1')
        ->and($values['Conversion Rate'])->toBe('100.00%')
        ->and($values['Active Duration'])->toBe('12.50 s');

    $chartWidget = app(EventTrendWidget::class);
    $data = filamentSignals_invokeProtected($chartWidget, 'getData');

    expect($data['datasets'][0]['data'])->toBe([3])
        ->and($data['datasets'][1]['label'])->toBe('Registrations')
        ->and($data['datasets'][1]['data'])->toBe([1])
        ->and(filamentSignals_invokeProtected($chartWidget, 'getType'))->toBe('line');

    $today = CarbonImmutable::now()->toDateString();
    $filters = ['property' => $propertyA->id, 'from' => $today, 'to' => $today, 'compare' => true];
    $statsWidget->pageFilters = $filters;
    $filtered = filamentSignals_invokeProtected($statsWidget, 'getStats');
    expect($filtered[0]->getLabel())->toBe('Visitors')
        ->and($filtered[0]->getValue())->toBe('1')
        ->and($filtered[0]->getDescription())->toContain('No prior baseline');

    $chartWidget->pageFilters = $filters;
    $comparison = filamentSignals_invokeProtected($chartWidget, 'getData');
    expect($comparison['labels'])->toBe([$today])
        ->and($comparison['datasets'][0]['data'])->toBe([3])
        ->and($comparison['datasets'][2]['data'])->toBe([null]);

    expect(fn () => DashboardScope::fromFilters(['property' => $propertyB->id]))
        ->toThrow(HttpException::class);
});

it('registers the pending alerts widget on the dashboard', function (): void {
    $dashboard = app(SignalsDashboard::class);

    expect($dashboard->getWidgets())
        ->toContain(SignalsStatsWidget::class)
        ->toContain(EventTrendWidget::class)
        ->toContain(PendingSignalAlertsWidget::class);
});

it('refuses to build the pending alerts table without owner context', function (): void {
    app()->forgetInstance(OwnerResolverInterface::class);

    $widget = app(PendingSignalAlertsWidget::class);

    expect(fn () => filamentSignals_invokeProtected($widget, 'getPendingAlertsQuery'))
        ->toThrow(NoCurrentOwnerException::class);
});

it('reflects privacy posture in the stats widget description', function (): void {
    $widget = app(SignalsStatsWidget::class);

    config()->set('signals.features.privacy.purposes.analytics', 'required');
    expect(filamentSignals_invokeProtected($widget, 'getDescription'))->toContain('Projected, consented activity');

    config()->set('signals.features.privacy.purposes.analytics', 'anonymous');
    expect(filamentSignals_invokeProtected($widget, 'getDescription'))->toContain('Projected activity');

    config()->set('signals.features.privacy.purposes.analytics', 'exempt');
    expect(filamentSignals_invokeProtected($widget, 'getDescription'))->toContain('Projected activity');
});
