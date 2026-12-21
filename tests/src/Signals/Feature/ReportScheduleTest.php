<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTransactionTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Contracts\ReportReadyTransport;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportNotifications;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportSchedules;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

uses(SignalsTransactionTestCase::class);

afterEach(fn () => CarbonImmutable::setTestNow());

it('processes report exports from the scheduler without an owner when scoping is disabled', function (?bool $enabled): void {
    config()->set('commerce-support.owner.enabled', false);
    config()->set('signals.owner.enabled', $enabled);
    OwnerContext::flushState();
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    expect(OwnerContext::resolve())->toBeNull()
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and(fn () => app(ProcessReportSchedules::class)->run())->toThrow(NoCurrentOwnerException::class);

    $this->artisan('signals:process-report-exports')
        ->expectsOutput('{"scheduled":0,"schedule_retry":0,"schedule_disabled":0,"ready":0,"retry":0,"failed":0,"expired":0,"notification_sent":0,"notification_retry":0,"notification_failed":0}')
        ->assertSuccessful();

    expect(OwnerContext::resolve())->toBeNull()
        ->and(OwnerContext::hasOverride())->toBeFalse();
})->with([[false], [null]]);

it('generates and delivers a populated scheduled report through an ownerless disabled batch', function (?bool $enabled): void {
    config()->set('commerce-support.owner.enabled', false);
    config()->set('signals.owner.enabled', $enabled);
    config()->set('signals.http.exports_enabled', true);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-01T12:00:00Z'));

    $property = TrackedProperty::query()->create(['name' => 'Global Schedule', 'slug' => 'global-schedule', 'timezone' => 'UTC']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events', 'slug' => 'global-schedule-events',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => []],
    ]);
    $user = User::query()->firstOrFail();
    $destination = ['owner_type' => null, 'owner_id' => null, 'to' => 'reports@example.com'];
    config()->set('signals.reporting.notifications.destinations.email.operations', $destination);
    foreach ([SignalPermission::ReportView, SignalPermission::ReportExport, SignalPermission::ReportSchedule, SignalPermission::DeliverEmail] as $ability) {
        Gate::define($ability, static fn (): bool => true);
    }

    $id = $this->actingAs($user)->postJson('/api/signals/analytics/schedules', [
        'report_id' => $report->id, 'cadence' => 'daily', 'format' => 'json',
        'notification_channel' => 'email', 'notification_destination' => 'operations',
    ])->assertCreated()->json('id');

    OwnerContext::flushState();
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    $transport = Mockery::mock(ReportReadyTransport::class);
    $transport->shouldReceive('sendReportReady')->once()->with('email', $destination, Mockery::type('string'));
    app()->instance(ReportReadyTransport::class, $transport);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T00:01:00Z'));
    $this->artisan('signals:process-report-exports')
        ->expectsOutput('{"scheduled":1,"schedule_retry":0,"schedule_disabled":0,"ready":1,"retry":0,"failed":0,"expired":0,"notification_sent":1,"notification_retry":0,"notification_failed":0}')
        ->assertSuccessful();

    $schedule = SignalReportSchedule::query()->findOrFail($id);
    $export = SignalReportExport::query()->findOrFail($schedule->last_export_id);
    expect($schedule->owner_type)->toBeNull()
        ->and($schedule->owner_id)->toBeNull()
        ->and($export->owner_type)->toBeNull()
        ->and($export->owner_id)->toBeNull()
        ->and($export->status)->toBe('ready')
        ->and($export->notification_status)->toBe('sent')
        ->and($export->notification_attempts)->toBe(1)
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and(OwnerContext::resolve())->toBeNull();
    $transport->shouldHaveReceived('sendReportReady')->with('email', $destination, $export->id)->once();

    $this->artisan('signals:process-report-exports')
        ->expectsOutput('{"scheduled":0,"schedule_retry":0,"schedule_disabled":0,"ready":0,"retry":0,"failed":0,"expired":0,"notification_sent":0,"notification_retry":0,"notification_failed":0}')
        ->assertSuccessful();

    expect(SignalReportExport::query()->count())->toBe(1)
        ->and(OwnerContext::hasOverride())->toBeFalse();
})->with([[false], [null]]);

it('delivers a scheduled local-calendar report once and stops when permission is revoked', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-01T12:00:00Z'));
    $property = TrackedProperty::query()->create(['name' => 'Schedule', 'slug' => 'schedule', 'timezone' => 'Asia/Kuala_Lumpur']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events', 'slug' => 'schedule-events',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => []],
    ]);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => true);
    $url = '/api/signals/analytics/schedules';
    $id = $this->actingAs($user)->postJson($url, ['report_id' => $report->id, 'cadence' => 'daily', 'format' => 'json'])->assertCreated()->json('id');
    expect(SignalReportSchedule::query()->findOrFail($id)->next_at->utc()->toIso8601String())->toBe('2026-10-01T16:00:00+00:00');
    expect(app(ProcessReportSchedules::class)->run()['scheduled'])->toBe(0);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-01T16:01:00Z'));
    expect(app(ProcessReportSchedules::class)->run())->toBe(['scheduled' => 1, 'schedule_retry' => 0, 'schedule_disabled' => 0])
        ->and(app(ProcessReportSchedules::class)->run()['scheduled'])->toBe(0)
        ->and(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
    $exportId = $this->getJson($url)->assertOk()->assertJsonPath('schedules.0.id', $id)->json('schedules.0.last_export_id');
    $this->getJson('/api/signals/analytics/exports')->assertOk()->assertJsonPath('exports.0.id', $exportId);
    $this->getJson('/api/signals/analytics/exports/' . $exportId . '/download')->assertOk()->assertJsonPath('rows.0.value', '0');

    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => false);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T16:01:00Z'));
    expect(app(ProcessReportSchedules::class)->run()['schedule_disabled'])->toBe(1);
    $this->getJson($url)->assertForbidden();
    Gate::define(SignalPermission::ReportSchedule, static fn (): bool => true);
    $this->getJson($url)->assertOk()->assertJsonPath('schedules.0.is_active', false);
    $this->deleteJson($url . '/' . $id)->assertNoContent();
});

it('leases authorized report notifications, retries failures and rejects revoked channel access', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-01T12:00:00Z'));
    $property = TrackedProperty::query()->create(['name' => 'Notification', 'slug' => 'notification', 'timezone' => 'UTC']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events', 'slug' => 'notification-events',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => []],
    ]);
    $user = User::query()->firstOrFail();
    $destination = ['owner_type' => $user->getMorphClass(), 'owner_id' => (string) $user->getKey(), 'to' => 'reports@example.com'];
    config()->set('signals.http.exports_enabled', true);
    config()->set('signals.reporting.notifications.destinations.email.operations', $destination);
    config()->set('signals.reporting.notifications.destinations.email.foreign', [...$destination, 'owner_id' => 'another-owner']);
    foreach ([SignalPermission::ReportView, SignalPermission::ReportExport, SignalPermission::ReportSchedule, SignalPermission::DeliverEmail] as $ability) {
        Gate::define($ability, static fn (): bool => true);
    }

    $url = '/api/signals/analytics/schedules';
    $payload = ['report_id' => $report->id, 'cadence' => 'daily', 'format' => 'json', 'notification_channel' => 'email', 'notification_destination' => 'operations'];
    $this->actingAs($user)->postJson($url, [...$payload, 'notification_destination' => 'foreign'])->assertUnprocessable();
    $this->postJson($url, [...$payload, 'notification_destination' => 'https://example.com'])->assertUnprocessable();
    $id = $this->postJson($url, $payload)->assertCreated()->json('id');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T00:01:00Z'));
    expect(app(ProcessReportSchedules::class)->run()['scheduled'])->toBe(1)
        ->and(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
    $exportId = SignalReportSchedule::query()->findOrFail($id)->last_export_id;
    $transport = Mockery::mock(ReportReadyTransport::class);
    $transport->shouldReceive('sendReportReady')->once()->with('email', $destination, $exportId)->andThrow(new RuntimeException('unavailable'));
    $transport->shouldReceive('sendReportReady')->once()->with('email', $destination, $exportId);
    app()->instance(ReportReadyTransport::class, $transport);

    expect(app(ProcessReportNotifications::class)->run()['notification_retry'])->toBe(1)
        ->and(app(ProcessReportNotifications::class)->run()['notification_sent'])->toBe(0);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T00:07:00Z'));
    expect(app(ProcessReportNotifications::class)->run()['notification_sent'])->toBe(1)
        ->and(app(ProcessReportNotifications::class)->run()['notification_sent'])->toBe(0)
        ->and(SignalReportExport::query()->findOrFail($exportId)->notification_attempts)->toBe(2);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-03T00:01:00Z'));
    expect(app(ProcessReportSchedules::class)->run()['scheduled'])->toBe(1)
        ->and(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
    Gate::define(SignalPermission::DeliverEmail, static fn (): bool => false);
    expect(app(ProcessReportNotifications::class)->run()['notification_failed'])->toBe(1);
    $nextExportId = SignalReportSchedule::query()->findOrFail($id)->last_export_id;
    expect(SignalReportExport::query()->findOrFail($nextExportId)->notification_status)->toBe('failed');
});
