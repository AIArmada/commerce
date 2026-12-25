<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTransactionTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessReportExports;
use AIArmada\Signals\Features\Reporting\Actions\RequestReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

uses(SignalsTransactionTestCase::class);

it('creates a complete encrypted export beyond the interactive limit and enforces owner, requester and expiry', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Exports', 'slug' => 'exports', 'currency' => 'MYR']);
    $user = User::query()->firstOrFail();

    foreach (range(1, 501) as $index) {
        SignalEvent::query()->create(['consent_basis' => 'anonymous',
            'tracked_property_id' => $property->id,
            'event_name' => 'custom.export',
            'event_category' => 'engagement',
            'occurred_at' => '2026-10-01T12:00:00Z',
            'path' => '/catalog/' . $index,
        ]);
    }

    $settings = ['metric' => 'count', 'dimensions' => ['path'], 'event_names' => ['custom.export'], 'limit' => 500];
    $scope = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, eventNames: ['custom.export'], dimensions: ['path'], limit: 500);
    expect(app(AnalyticsRead::class)->query($scope)['truncated'])->toBeTrue();

    $payload = ['from' => '2026-10-01', 'until' => '2026-10-01', 'property_id' => $property->id, 'settings' => $settings, 'format' => 'json'];
    $url = '/api/signals/analytics/exports';

    $this->postJson($url, $payload)->assertNotFound();
    $this->actingAs($user)->postJson($url, $payload)->assertNotFound();
    config()->set('signals.http.exports_enabled', true);
    auth()->forgetGuards();
    $this->postJson($url, $payload)->assertUnauthorized();
    $this->actingAs($user);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => false);
    $this->postJson($url, $payload)->assertForbidden();
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $id = $this->postJson($url, $payload)->assertAccepted()->json('id');

    $this->getJson($url . '/' . $id)->assertOk()->assertJsonPath('status', 'pending');
    $this->getJson($url . '/' . $id . '/download')->assertNotFound();
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1)
        ->and(app(ProcessReportExports::class)->run()['ready'])->toBe(0);

    $this->getJson($url . '/' . $id)->assertOk()->assertJsonPath('rows', 501)->assertJsonPath('status', 'ready');
    $this->getJson($url . '/' . $id . '/download')->assertOk()->assertJsonCount(501, 'rows')->assertJsonPath('truncated', false);
    $exportRecord = SignalReportExport::query()->findOrFail($id);
    expect($exportRecord->storage_path)->toBeString()->not->toContain('/catalog/');
    $stored = OwnerFilesystem::get(OwnerContext::resolve(), (string) $exportRecord->storage_path);
    expect($stored)->toBeString()->not->toContain('/catalog/');

    $other = User::query()->create(['name' => 'Other requester', 'email' => 'report-export-other@example.test', 'password' => 'secret']);
    $this->actingAs($other)->getJson($url . '/' . $id . '/download')->assertNotFound();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    $this->actingAs($user)->getJson($url . '/' . $id . '/download')->assertNotFound();
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($user));
    SignalReportExport::query()->whereKey($id)->update(['expires_at' => CarbonImmutable::now()->subSecond()]);
    $this->getJson($url . '/' . $id)->assertNotFound();
    expect(app(ProcessReportExports::class)->run()['expired'])->toBe(1);
});

it('rejects persisted experience recording and resolved geographic exports', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Sensitive export', 'slug' => 'sensitive-export']);
    $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id, metric: 'sessions', dimensions: ['city']);

    expect(fn () => $query->assertExportable())->toThrow(InvalidArgumentException::class);
});

it('invalidates both pending and generated exports when subject data is erased', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Export privacy', 'slug' => 'export-privacy']);
    $unrelated = TrackedProperty::query()->create(['name' => 'Other exports', 'slug' => 'other-exports']);
    $user = User::query()->firstOrFail();
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $consent = app(ManageSignalConsent::class);
    $consent->grant($property->id, 'export-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $exports = app(RequestReportExport::class);
    $query = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id);
    $ready = $exports->run($query, 'json', $user);
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(1);
    $pending = $exports->run($query, 'csv', $user);
    $other = $exports->run(new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $unrelated->id), 'json', $user);

    app(ManageSignalSubject::class)->delete($property->id, 'export-subject');

    expect(SignalReportExport::query()->whereKey([$ready, $pending])->exists())->toBeFalse()
        ->and(SignalReportExport::query()->whereKey($other)->exists())->toBeTrue();
});

it('rechecks requester authorization before generating a queued export', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Revoked export', 'slug' => 'revoked-export']);
    $user = User::query()->firstOrFail();
    config()->set('signals.http.exports_enabled', true);
    Gate::define(SignalPermission::ReportView, static fn (): bool => true);
    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $url = '/api/signals/analytics/exports';
    $id = $this->actingAs($user)->postJson($url, [
        'from' => '2026-10-01', 'until' => '2026-10-01', 'property_id' => $property->id,
        'settings' => ['metric' => 'count'], 'format' => 'json',
    ])->assertAccepted()->json('id');

    Gate::define(SignalPermission::ReportExport, static fn (): bool => false);

    expect(app(ProcessReportExports::class)->run()['failed'])->toBe(1);
    $record = SignalReportExport::query()->findOrFail($id);
    expect($record->status)->toBe('failed')
        ->and($record->failure_code)->toBe('scope_or_permission_unavailable')
        ->and($record->storage_path)->toBeNull()
        ->and($record->claim_token)->toBeNull();

    Gate::define(SignalPermission::ReportExport, static fn (): bool => true);
    $this->getJson($url . '/' . $id . '/download')->assertNotFound();
    expect(app(ProcessReportExports::class)->run()['ready'])->toBe(0);
});
