<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders\EntryPoints\Listeners;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Contracts\CommunicationReferenceWriter;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Features\Delivery\Actions\DispatchManagedNotificationAction;
use AIArmada\Engagement\Enums\ReminderStatus;
use AIArmada\Engagement\Events\ReminderDue;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;

final class DispatchReminderThroughCommunications
{
    public function __construct(
        private readonly DispatchManagedNotificationAction $dispatcher,
        private readonly CommunicationReferenceWriter $references,
    ) {}

    public function handle(ReminderDue $event): void
    {
        $reminder = Reminder::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Reminder::class, $event->reminderId)
            : Reminder::query()->whereKey($event->reminderId)->firstOrFail();

        if (! in_array($reminder->status, [ReminderStatus::Pending, ReminderStatus::Scheduled], true)) {
            return;
        }

        if ($event->claimToken !== null && (! is_string($reminder->claim_token) || ! hash_equals($reminder->claim_token, $event->claimToken))) {
            return;
        }

        if ($reminder->expires_at !== null && ! $reminder->expires_at->isFuture()) {
            return;
        }

        $recipient = $reminder->recipient;

        if (! $recipient instanceof Model) {
            throw new InvalidArgumentException('Reminder recipients must resolve to an Eloquent model.');
        }

        $notificationClass = $reminder->notification_class
            ?? config('engagement.notifications.reminder');

        if (! is_string($notificationClass) || ! is_a($notificationClass, Notification::class, true)) {
            throw new InvalidArgumentException('The configured reminder notification must extend Laravel Notification.');
        }

        $allowed = config('engagement.notifications.allowed', []);

        if (! is_array($allowed) || ! in_array($notificationClass, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Notification class [%s] is not in the engagement.notifications.allowed allowlist.', $notificationClass));
        }

        $notification = app($notificationClass);

        if (! $notification instanceof Notification) {
            throw new InvalidArgumentException('The configured reminder notification must resolve to a Laravel Notification.');
        }

        $communication = $this->dispatcher->handle(
            $recipient,
            $notification,
            new CommunicationContextData(
                purpose: 'engagement.reminder',
                subjectType: $reminder->remindable_type,
                subjectId: (string) $reminder->remindable_id,
                idempotencyKey: 'engagement-reminder:' . $reminder->getKey(),
                metadata: [
                    'reminder_id' => (string) $reminder->getKey(),
                    'reminder_type' => $reminder->reminder_type,
                    'channel' => $reminder->channel,
                    'reminder_metadata' => $reminder->metadata ?? [],
                ],
            ),
        );

        $this->references->handle(
            (string) $communication->getKey(),
            $reminder::class,
            (string) $reminder->getKey(),
            'engagement_reminder',
            ['reminder_type' => $reminder->reminder_type],
        );
    }
}
