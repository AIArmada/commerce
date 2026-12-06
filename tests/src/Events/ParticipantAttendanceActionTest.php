<?php

declare(strict_types=1);

use AIArmada\Events\Features\Attendance\Actions\UpdateParticipantAttendanceAction;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceData;
use AIArmada\Events\Features\Attendance\Api\ParticipantAttendanceStatus;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('records corrects and clears one participant attendance with immutable history', function (): void {
    $event = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $occurrence->id]);
    $participant = $registration->participants()->create(['event_id' => $event->id, 'name' => 'Participant']);
    $data = new ParticipantAttendanceData($event->id, $participant->id, (string) Str::uuid(), 'operator', $occurrence->id);
    $action = app(UpdateParticipantAttendanceAction::class);

    $first = $action->handle($data, ParticipantAttendanceStatus::Attended);
    $corrected = $action->handle($data, ParticipantAttendanceStatus::DidNotAttend);

    expect($corrected->attendanceId)->toBe($first->attendanceId)
        ->and($corrected->reversesCheckIn())->toBeTrue()
        ->and(EventAttendance::query()->findOrFail($first->attendanceId)->checked_in_at)->toBeNull();

    $cleared = $action->clear($data);
    expect($cleared?->reversesCheckIn())->toBeFalse()
        ->and($action->clear($data))->toBeNull();

    $row = EventAttendance::query()->findOrFail($first->attendanceId);
    expect($row->cancelled_at)->not->toBeNull()
        ->and($row->logs()->count())->toBe(3);
});

it('rejects foreign scopes and rolls back attendance and its history together', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $foreign = EventOccurrence::factory()->create(['event_id' => $other->id]);
    $registration = EventRegistration::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $occurrence->id]);
    $participant = $registration->participants()->create(['event_id' => $event->id, 'name' => 'Participant']);
    $actor = (string) Str::uuid();
    $action = app(UpdateParticipantAttendanceAction::class);
    $invalid = new ParticipantAttendanceData($event->id, $participant->id, $actor, 'operator', $foreign->id);

    expect(fn () => $action->handle($invalid, ParticipantAttendanceStatus::Attended))->toThrow(InvalidArgumentException::class);

    $valid = new ParticipantAttendanceData($event->id, $participant->id, $actor, 'operator', $occurrence->id);

    expect(fn () => DB::transaction(function () use ($action, $valid): void {
        $action->handle($valid, ParticipantAttendanceStatus::Attended);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    expect(EventAttendance::query()->where('event_id', $event->id)->exists())->toBeFalse();
});
