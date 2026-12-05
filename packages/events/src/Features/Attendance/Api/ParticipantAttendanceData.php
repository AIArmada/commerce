<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Api;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ParticipantAttendanceData
{
    public function __construct(
        public string $eventId,
        public string $participantId,
        public string $actorId,
        public string $actorType,
        public ?string $occurrenceId = null,
        public ?string $sessionId = null,
        public ?string $note = null,
        public string $source = 'manual_attendance',
    ) {
        foreach ([$eventId, $participantId, $actorId, $occurrenceId, $sessionId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid attendance identifier.');
            }
        }

        if (mb_trim($actorType) === '' || mb_strlen($actorType) > 255 || mb_trim($source) === '' || mb_strlen($source) > 64 || ($note !== null && mb_strlen($note) > 5000)) {
            throw new InvalidArgumentException('Invalid attendance actor, source or note.');
        }
    }
}
