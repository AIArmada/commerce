<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Api;

enum ParticipantAttendanceStatus: string
{
    case Attended = 'attended';
    case DidNotAttend = 'did_not_attend';
    case NotRecorded = 'not_recorded';
}
