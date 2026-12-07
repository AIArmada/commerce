<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Api;

final readonly class ParticipantCheckInResult
{
    public function __construct(
        public string $attendanceId,
        public string $registrationId,
        public bool $created,
    ) {}
}
