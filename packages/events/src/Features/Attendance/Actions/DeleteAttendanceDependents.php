<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Attendance\Actions;

use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Attendance\Models\EventAttendanceLog;
use LogicException;

final readonly class DeleteAttendanceDependents
{
    public function handle(EventAttendance $attendance): void
    {
        $connection = $attendance->getConnection();

        if ($connection !== (new EventAttendanceLog)->getConnection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Attendance deletion requires a shared database transaction.');
        }

        $attendance->newQuery()->whereKey($attendance->getKey())->lockForUpdate()->firstOrFail();

        foreach ($attendance->logs()->lazyById(200) as $log) {
            if ($log->delete() !== true) {
                throw new LogicException('Attendance log deletion was vetoed.');
            }
        }
    }
}
