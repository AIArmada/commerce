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

it('resolves final models for event exports regardless of removed config', function (string $key, string $exporter, string $model, string $ignored): void {
    config()->set('events.models.' . $key, $ignored);

    expect($exporter::getModel())->toBe($model);

    config()->set('events.models.' . $key, $model);

    expect($exporter::getModel())->toBe($model);
})->with([
    'event' => ['event', EventExporter::class, Event::class, EventRegistration::class],
    'occurrence' => ['occurrence', EventOccurrenceExporter::class, EventOccurrence::class, EventSession::class],
    'session' => ['session', EventSessionExporter::class, EventSession::class, EventOccurrence::class],
    'registration' => ['registration', EventRegistrationExporter::class, EventRegistration::class, Event::class],
    'attendance' => ['attendance', EventAttendanceExporter::class, EventAttendance::class, Event::class],
]);

it('ignores incompatible removed catalog bindings and returns final models', function (string $key, string $wrongModel, string $model): void {
    config()->set('events.models.' . $key, $wrongModel);

    expect(ModelResolver::resolve($key))->toBe($model);
})->with([
    'event' => ['event', EventRegistration::class, Event::class],
    'occurrence' => ['occurrence', EventSession::class, EventOccurrence::class],
    'session' => ['session', EventOccurrence::class, EventSession::class],
]);
