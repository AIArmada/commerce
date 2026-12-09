<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportSchedules;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

uses(SignalsTestCase::class);

afterEach(static fn () => CarbonImmutable::setTestNow());

it('delivers a scheduled local-calendar report once and stops when permission is revoked', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-01T12:00:00Z'));
    $property = TrackedProperty::query()->create(['name' => 'Schedule', 'slug' => 'schedule', 'timezone' => 'Asia/Kuala_Lumpur']);
    $report = SavedSignalReport::query()->create([
        'tracked_property_id' => $property->id, 'name' => 'Events', 'slug' => 'schedule-events',
        'report_type' => 'event_explorer', 'settings' => ['metric' => 'count', 'dimensions' => []],
    ]);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define('signal-report.view', static fn (): bool => true);
    Gate::define('signal-report.export', static fn (): bool => true);
    Gate::define('signal-report.schedule', static fn (): bool => true);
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

    Gate::define('signal-report.schedule', static fn (): bool => false);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T16:01:00Z'));
    expect(app(ProcessReportSchedules::class)->run()['schedule_disabled'])->toBe(1);
    $this->getJson($url)->assertForbidden();
    Gate::define('signal-report.schedule', static fn (): bool => true);
    $this->getJson($url)->assertOk()->assertJsonPath('schedules.0.is_active', false);
    $this->deleteJson($url . '/' . $id)->assertNoContent();
});
