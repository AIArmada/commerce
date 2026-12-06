<?php

declare(strict_types=1);

use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Registrations\Actions\MergeEventRegistrationMetadataAction;
use AIArmada\Events\Features\Registrations\Data\RegistrationCheckoutMetadata;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationAnswer;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
});

it('deletes registration descendants leaf first with participant-linked answers and attendance logs', function (): void {
    $event = Event::factory()->create();
    $root = EventRegistration::factory()->create(['event_id' => $event->id]);
    $child = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'parent_registration_id' => $root->id,
    ]);
    $participant = EventRegistrationParticipant::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $child->id,
    ]);
    $answer = EventRegistrationAnswer::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $child->id,
        'event_registration_participant_id' => $participant->id,
    ]);
    $attendance = EventAttendance::factory()->create([
        'event_id' => $event->id,
        'event_registration_participant_id' => $participant->id,
    ]);
    $log = EventAttendanceLog::factory()->create([
        'event_attendance_id' => $attendance->id,
        'source' => 'manual',
    ]);
    $deleted = [];

    EventFacade::listen('eloquent.deleted: ' . EventRegistration::class, function (EventRegistration $registration) use (&$deleted): void {
        $deleted[] = $registration->id;
    });

    expect($root->delete())->toBeTrue()
        ->and($deleted)->toBe([$child->id, $root->id])
        ->and(EventRegistrationAnswer::query()->whereKey($answer)->exists())->toBeFalse()
        ->and(EventRegistrationParticipant::query()->whereKey($participant)->exists())->toBeFalse()
        ->and(EventAttendance::query()->whereKey($attendance)->exists())->toBeFalse()
        ->and(EventAttendanceLog::query()->whereKey($log)->exists())->toBeFalse();
});

it('rejects a foreign descendant and a parent cycle before deleting registrations', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $root = EventRegistration::factory()->create(['event_id' => $event->id]);
    $child = EventRegistration::factory()->create([
        'event_id' => $other->id,
        'parent_registration_id' => $root->id,
    ]);

    expect(fn (): mixed => $root->delete())->toThrow(LogicException::class, 'A child registration belongs to a different event than its parent.')
        ->and(EventRegistration::query()->whereKey([$root->id, $child->id])->count())->toBe(2);

    DB::table($child->getTable())->where('id', $child->id)->update(['event_id' => $event->id]);
    DB::table($root->getTable())->where('id', $root->id)->update(['parent_registration_id' => $child->id]);

    expect(fn (): mixed => $root->refresh()->delete())->toThrow(LogicException::class, 'A registration parent cycle prevents safe recursive deletion.')
        ->and(EventRegistration::query()->whereKey([$root->id, $child->id])->count())->toBe(2);
});

it('rolls back deleted descendants when a registration deletion is vetoed', function (): void {
    $event = Event::factory()->create();
    $root = EventRegistration::factory()->create(['event_id' => $event->id]);
    $child = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'parent_registration_id' => $root->id,
    ]);
    $participant = EventRegistrationParticipant::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $child->id,
    ]);

    EventFacade::listen('eloquent.deleting: ' . EventRegistration::class, static fn (EventRegistration $registration): ?bool => $registration->id === $root->id ? false : null);

    expect($root->delete())->toBeFalse()
        ->and(EventRegistration::query()->whereKey([$root->id, $child->id])->count())->toBe(2)
        ->and(EventRegistrationParticipant::query()->whereKey($participant)->exists())->toBeTrue();
});

it('merges checkout evidence atomically without overwriting existing evidence or unrelated metadata', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $first = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'metadata' => ['custom' => ['key' => 'value'], 'event_checkout' => ['identity_document' => ['protected' => 'opaque']]],
    ]);
    $second = EventRegistration::factory()->create(['event_id' => $event->id]);
    $foreign = EventRegistration::factory()->create(['event_id' => $other->id]);
    $batch = (string) Str::uuid();
    $writer = app(MergeEventRegistrationMetadataAction::class);
    $data = new RegistrationCheckoutMetadata($batch, ['version' => 'v1', 'accepted_by_id' => 'actor']);

    expect(fn () => $writer->handle($event->id, [$first->id, $foreign->id], $data))->toThrow(InvalidArgumentException::class)
        ->and(data_get($first->refresh()->metadata, 'event_checkout.batch_id'))->toBeNull();

    $writer->handle($event->id, [$first->id, $second->id], $data);
    $writer->handle($event->id, [$first->id, $second->id], $data);

    expect(data_get($first->refresh()->metadata, 'custom.key'))->toBe('value')
        ->and(data_get($first->metadata, 'event_checkout.identity_document.protected'))->toBe('opaque')
        ->and(data_get($second->refresh()->metadata, 'event_checkout.batch_id'))->toBe($batch)
        ->and(fn () => $writer->handle($event->id, [$first->id], new RegistrationCheckoutMetadata($batch, ['version' => 'v2'])))->toThrow(LogicException::class)
        ->and(data_get($first->refresh()->metadata, 'event_checkout.agreement.version'))->toBe('v1');
});
