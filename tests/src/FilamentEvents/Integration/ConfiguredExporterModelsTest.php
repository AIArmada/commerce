<?php

declare(strict_types=1);

use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\EntryPoints\Exporters\EventAttendanceExporter;
use AIArmada\FilamentEvents\EntryPoints\Exporters\EventExporter;
use AIArmada\FilamentEvents\EntryPoints\Exporters\EventOccurrenceExporter;
use AIArmada\FilamentEvents\EntryPoints\Exporters\EventRegistrationExporter;
use AIArmada\FilamentEvents\EntryPoints\Exporters\EventSessionExporter;

final class ExportConfiguredEvent extends Event {}

final class ExportConfiguredOccurrence extends EventOccurrence {}

final class ExportConfiguredSession extends EventSession {}

final class ExportConfiguredRegistration extends EventRegistration {}

final class ExportConfiguredAttendance extends EventAttendance {}

it('resolves configured models for event exports without caching the binding', function (string $key, string $exporter, string $default, string $configured): void {
    config()->set('events.models.' . $key, $default);

    expect($exporter::getModel())->toBe($default);

    config()->set('events.models.' . $key, $configured);

    expect($exporter::getModel())->toBe($configured);

    config()->set('events.models.' . $key, $default);

    expect($exporter::getModel())->toBe($default);
})->with([
    'event' => ['event', EventExporter::class, Event::class, ExportConfiguredEvent::class],
    'occurrence' => ['occurrence', EventOccurrenceExporter::class, EventOccurrence::class, ExportConfiguredOccurrence::class],
    'session' => ['session', EventSessionExporter::class, EventSession::class, ExportConfiguredSession::class],
    'registration' => ['registration', EventRegistrationExporter::class, EventRegistration::class, ExportConfiguredRegistration::class],
    'attendance' => ['attendance', EventAttendanceExporter::class, EventAttendance::class, ExportConfiguredAttendance::class],
]);

it('rejects incompatible catalog model bindings before reads or writes', function (string $key, string $wrongModel): void {
    config()->set('events.models.' . $key, $wrongModel);

    expect(fn () => ModelResolver::resolve($key))->toThrow(RuntimeException::class);
})->with([
    'event' => ['event', EventRegistration::class],
    'occurrence' => ['occurrence', EventSession::class],
    'session' => ['session', EventOccurrence::class],
]);
