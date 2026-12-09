<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders\Api;

use AIArmada\Engagement\Data\ReminderData;

interface RemindersApi
{
    public function reminderModelClass(): string;

    /** @param array<string, mixed> $options */
    public function setReminderByIdentity(string $recipientType, string $recipientId, string $subjectType, string $subjectId, string $reminderType, array $options = []): ReminderData;

    public function cancelReminderById(string $reminderId): void;

    public function markReminderSentById(string $reminderId): void;

    public function dueReminderCount(): int;
}
