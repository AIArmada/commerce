<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Api;

interface ParticipantAttendanceDeletion
{
    public function deleteForParticipant(string $eventId, string $registrationId, string $participantId): void;
}
