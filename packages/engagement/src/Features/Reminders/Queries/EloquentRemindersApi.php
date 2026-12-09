<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders\Queries;

use AIArmada\Engagement\Contracts\Remindable;
use AIArmada\Engagement\Data\ReminderData;
use AIArmada\Engagement\Enums\ReminderStatus;
use AIArmada\Engagement\Features\Reminders\Actions\ManageRemindersAction;
use AIArmada\Engagement\Features\Reminders\Api\RemindersApi;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use AIArmada\Engagement\Support\EngagementIdentityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentRemindersApi implements RemindersApi
{
    public function __construct(
        private ManageRemindersAction $reminders,
        private ReminderDataMapper $mapper,
    ) {}

    public function reminderModelClass(): string
    {
        return Reminder::class;
    }

    public function setReminderByIdentity(string $recipientType, string $recipientId, string $subjectType, string $subjectId, string $reminderType, array $options = []): ReminderData
    {
        return $this->mapper->fromReminder($this->reminders->setReminder(
            EngagementIdentityResolver::actor($recipientType, $recipientId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Remindable::class),
            $reminderType,
            $options,
        ));
    }

    public function cancelReminderById(string $reminderId): void
    {
        $this->reminders->cancelRecord($this->reminder($reminderId));
    }

    public function markReminderSentById(string $reminderId): void
    {
        $this->reminders->markSent($this->reminder($reminderId));
    }

    public function dueReminderCount(): int
    {
        $now = CarbonImmutable::now();

        return Reminder::query()->forOwner()
            ->whereIn('status', [ReminderStatus::Pending, ReminderStatus::Scheduled])
            ->where('remind_at', '<=', $now)
            ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->count();
    }

    private function reminder(string $reminderId): Reminder
    {
        return Reminder::query()->findOrFail($reminderId);
    }
}
