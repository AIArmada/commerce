<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Api;

final readonly class ParticipantAttendanceMutation
{
    public function __construct(
        public string $attendanceId,
        public ?ParticipantAttendanceStatus $previousStatus,
        public ParticipantAttendanceStatus $status,
    ) {}

    public function reversesCheckIn(): bool
    {
        return $this->previousStatus === ParticipantAttendanceStatus::Attended
            && $this->status !== ParticipantAttendanceStatus::Attended;
    }
}
