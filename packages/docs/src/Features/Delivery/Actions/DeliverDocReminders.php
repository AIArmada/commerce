<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Features\Delivery\Queries\DueDocReminders;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class DeliverDocReminders
{
    public function __construct(
        private DocEmailService $emailService,
        private DueDocReminders $dueDocReminders,
    ) {}

    public function execute(?string $docId, int $daysBeforeDue, int $daysAfterOverdue, ?string $ownerType, string | int | null $ownerId): void
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);

        OwnerContext::withOwner($owner, function () use ($docId, $daysBeforeDue, $daysAfterOverdue): void {
            if ($docId !== null) {
                $this->sendReminderForDoc($docId);

                return;
            }

            $this->sendRemindersForUpcomingDue($daysBeforeDue);
            $this->sendRemindersForOverdue($daysAfterOverdue);
        });
    }

    private function sendReminderForDoc(string $docId): void
    {
        try {
            $doc = (new Doc)->getConnection()->transaction(function () use ($docId): ?Doc {
                $doc = Str::isUuid($docId) ? $this->dueDocReminders->forCurrentOwner(false)->lockForUpdate()->find($docId) : null;
                $recipientEmail = $this->getRecipientEmail($doc);

                if (! $doc || ! $recipientEmail) {
                    Log::warning('docs.reminder: Document not found or has no recipient email', [
                        'doc_id' => $docId,
                    ]);

                    return null;
                }

                if (filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
                    Log::warning('docs.reminder: Document has an invalid recipient email', [
                        'doc_id' => $docId,
                    ]);

                    return null;
                }

                if (! $this->shouldSendReminder($doc)) {
                    return null;
                }

                $this->emailService->sendReminder($doc, $recipientEmail, metadata: ['reminder_type' => 'manual']);

                return $doc;
            });

            if ($doc !== null) {
                Log::info('docs.reminder: Reminder queued', [
                    'doc_id' => $doc->id,
                    'doc_number' => $doc->doc_number,
                ]);
            }
        } catch (Throwable $e) {
            Log::error('docs.reminder: Failed to send reminder', [
                'doc_id' => $docId,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function sendRemindersForUpcomingDue(int $daysBeforeDue): void
    {
        $this->sendScheduledBatch($daysBeforeDue, false);
    }

    private function sendRemindersForOverdue(int $daysAfterOverdue): void
    {
        $this->sendScheduledBatch($daysAfterOverdue, true);
    }

    private function sendScheduledBatch(int $days, bool $overdue): void
    {
        $query = $overdue
            ? $this->dueDocReminders->overdueQuery($days, false)
            : $this->dueDocReminders->dueSoonQuery($days, false);

        $sent = 0;

        foreach ($this->dueDocReminders->scheduledCandidates($query) as $doc) {
            if ($this->sendScheduledReminder($doc, $days, $overdue) && ++$sent === 500) {
                break;
            }
        }
    }

    private function sendScheduledReminder(Doc $doc, int $days, bool $overdue): bool
    {
        try {
            if ($this->emailService->sendScheduledReminder((string) $doc->getKey(), $days, $overdue, $this->dueDocReminders) !== null) {
                Log::info('docs.reminder: Scheduled reminder sent', ['doc_id' => $doc->id]);

                return true;
            }
        } catch (Throwable $exception) {
            Log::error('docs.reminder: Failed to send scheduled reminder', [
                'doc_id' => $doc->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return false;
    }

    private function shouldSendReminder(Doc $doc): bool
    {
        return $doc->status->equals(Draft::class)
            || $doc->status->equals(Pending::class)
            || $doc->status->equals(Sent::class)
            || $doc->status->equals(Overdue::class);
    }

    private function getRecipientEmail(?Doc $doc): ?string
    {
        if (! $doc) {
            return null;
        }

        $customerData = $doc->customer_data;

        $value = is_array($customerData) ? ($customerData['email'] ?? null) : null;

        return is_string($value) && mb_trim($value) !== '' ? mb_trim($value) : null;
    }
}
