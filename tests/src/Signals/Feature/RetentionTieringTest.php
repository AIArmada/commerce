<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\PruneSignalTelemetry;
use AIArmada\Signals\Features\Ingestion\Api\ConsentBasis;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsentEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Support\RetentionPolicy;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

function retentionProperty(string $slug): TrackedProperty
{
    return TrackedProperty::query()->create([
        'name' => 'Retention ' . $slug,
        'slug' => $slug,
        'write_key' => 'wk-' . $slug,
    ]);
}

it('scrubs IP addresses independently after retention.days.ip and skips when null', function (): void {
    $property = retentionProperty('ret-ip');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'ip-sub', ['analytics'], CarbonImmutable::now()->addDay());
    $ingest = app(IngestSignalEvent::class);

    $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
        'session_identifier' => 'sess-old-ip',
        'ip_address' => '203.0.113.10',
        'occurred_at' => CarbonImmutable::now()->subDays(40)->toIso8601String(),
    ], trusted: false);

    $ingest->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
        'session_identifier' => 'sess-new-ip',
        'ip_address' => '203.0.113.20',
        'occurred_at' => CarbonImmutable::now()->subDays(5)->toIso8601String(),
    ], trusted: false);

    config()->set('signals.retention.days.ip', null);
    app(PruneSignalTelemetry::class)->run();
    expect(SignalSession::query()->where('session_identifier', 'sess-old-ip')->sole()->ip_address)->toBe('203.0.113.0');

    config()->set('signals.retention.days.ip', 30);
    app(PruneSignalTelemetry::class)->run();
    expect(SignalSession::query()->where('session_identifier', 'sess-old-ip')->sole()->ip_address)->toBeNull()
        ->and(SignalSession::query()->where('session_identifier', 'sess-new-ip')->sole()->ip_address)->toBe('203.0.113.0');
});

it('validates anonymize_raw and gates raw anonymization on pending projections', function (): void {
    config()->set('signals.retention.days.events', 90);
    config()->set('signals.retention.days.sessions', 180);
    config()->set('signals.retention.days.anonymize_raw', 90);

    expect(fn () => RetentionPolicy::anonymizeRawDays(null, null))->toThrow(InvalidArgumentException::class);

    config()->set('signals.retention.days.anonymize_raw', 30);
    $property = retentionProperty('ret-anon-raw');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'anon-raw-sub', ['analytics', 'marketing'], CarbonImmutable::now()->addDay());
    app(IngestSignalEvent::class)->handle($property, [
        'event_name' => 'page_view',
        'consent_token' => $token,
        'session_identifier' => 'sess-anon-raw',
        'anonymous_id' => 'anon-raw-visitor',
        'ip_address' => '203.0.113.44',
        'utm_source' => 'email',
        'occurred_at' => CarbonImmutable::now()->subDays(45)->toIso8601String(),
    ], trusted: false);

    app(PruneSignalTelemetry::class)->run();
    expect(SignalEvent::query()->where('tracked_property_id', $property->id)->sole()->consent_basis)->toBe(ConsentBasis::Consent->value);

    $invalidations = Mockery::mock(InvalidatePropertyExports::class);
    $invalidations->shouldReceive('invalidate')->once()->with($property->id);
    app()->instance(InvalidatePropertyExports::class, $invalidations);

    app(ProcessSignalProjections::class)->run();
    app(PruneSignalTelemetry::class)->run();

    $event = SignalEvent::query()->where('tracked_property_id', $property->id)->sole();
    $session = SignalSession::query()->where('tracked_property_id', $property->id)->sole();

    expect($event->consent_id)->toBeNull()
        ->and($event->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($event->source)->toBeNull()
        ->and($session->consent_id)->toBeNull()
        ->and($session->consent_basis)->toBe(ConsentBasis::Anonymized->value)
        ->and($session->ip_address)->toBeNull()
        ->and($session->utm_source)->toBeNull();
});

it('prunes expired signal_consent_events older than retention.days.consent_audit', function (): void {
    $property = retentionProperty('ret-audit');
    app(ManageSignalConsent::class)->grant($property->id, 'old-audit-sub', ['analytics'], CarbonImmutable::now()->addDay());
    $audit = SignalConsentEvent::query()->where('tracked_property_id', $property->id)->sole();

    SignalConsentEvent::query()->whereKey($audit->id)->toBase()->update([
        'occurred_at' => CarbonImmutable::now()->subDays(1200),
    ]);

    config()->set('signals.retention.days.consent_audit', 1095);
    app(PruneSignalTelemetry::class)->run();

    expect(SignalConsentEvent::query()->whereKey($audit->id)->exists())->toBeFalse();
});
