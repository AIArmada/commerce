<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Api;

interface ParticipantAttendancePass
{
    public function resolve(string $participantId, ?string $occurrenceId, ?string $sessionId): ?string;
}
