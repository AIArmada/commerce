<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders\Api;

interface ReadsReminderState
{
    /** @return array<int, array<string, mixed>> */
    public function remindersFor(mixed $recipient, mixed $subject): array;
}
