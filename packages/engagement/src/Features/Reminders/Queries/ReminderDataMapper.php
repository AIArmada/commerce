<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders\Queries;

use AIArmada\Engagement\Data\ReminderData;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use BackedEnum;

final readonly class ReminderDataMapper
{
    public function fromReminder(Reminder $reminder): ReminderData
    {
        $status = $reminder->status;

        return new ReminderData(
            id: (string) $reminder->id,
            recipient_type: (string) $reminder->recipient_type,
            recipient_id: (string) $reminder->recipient_id,
            remindable_type: (string) $reminder->remindable_type,
            remindable_id: (string) $reminder->remindable_id,
            reminder_type: (string) $reminder->reminder_type,
            status: $status instanceof BackedEnum ? (string) $status->value : (string) $status,
            channel: $reminder->channel,
        );
    }
}
