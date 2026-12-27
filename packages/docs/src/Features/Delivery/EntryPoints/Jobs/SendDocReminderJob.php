<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Docs\Features\Delivery\Actions\DeliverDocReminders;
use AIArmada\Docs\Features\Delivery\Queries\DueDocReminders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

final class SendDocReminderJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public int $uniqueFor = 3600;

    public function __construct(
        public ?string $docId = null,
        public int $daysBeforeDue = 3,
        public int $daysAfterOverdue = 1,
        public ?string $ownerType = null,
        public string | int | null $ownerId = null,
        public bool $ownerBatch = false,
    ) {
        if ($docId === null || $ownerType !== null || $ownerId !== null) {
            return;
        }

        $config = OwnerScopeConfigFactory::fromConfig('docs.owner');

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $this->ownerType = $owner?->getMorphClass();
            $this->ownerId = $owner?->getKey();
        }
    }

    public function handle(DeliverDocReminders $deliverDocReminders, DueDocReminders $dueDocReminders): void
    {
        if ($this->shouldFanOutByOwner()) {
            $this->dispatchPerOwner($dueDocReminders);

            return;
        }

        $deliverDocReminders->execute(
            $this->docId,
            $this->daysBeforeDue,
            $this->daysAfterOverdue,
            $this->ownerType,
            $this->ownerId,
        );
    }

    /**
     * @return array<int, string>
     */
    public function tags(): array
    {
        return [
            'docs',
            'reminder',
            $this->docId ? "doc:{$this->docId}" : 'batch',
        ];
    }

    public function uniqueId(): string
    {
        return $this->overlapKey();
    }

    /**
     * @return array<int, WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->overlapKey()))->dontRelease()];
    }

    private function shouldFanOutByOwner(): bool
    {
        if ($this->docId !== null || $this->ownerBatch) {
            return false;
        }

        if (! OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            return false;
        }

        return $this->ownerType === null && $this->ownerId === null;
    }

    private function dispatchPerOwner(DueDocReminders $dueDocReminders): void
    {
        $owners = $dueDocReminders->ownerTuples($this->daysBeforeDue, $this->daysAfterOverdue);

        if ($owners->isEmpty()) {
            return;
        }

        foreach ($owners as $ownerTuple) {
            $ownerType = $ownerTuple->owner_type;
            $ownerId = $ownerTuple->owner_id;
            self::dispatch(
                docId: null,
                daysBeforeDue: $this->daysBeforeDue,
                daysAfterOverdue: $this->daysAfterOverdue,
                ownerType: $ownerType,
                ownerId: $ownerId,
                ownerBatch: true,
            );
        }
    }

    private function overlapKey(): string
    {
        if ($this->ownerBatch) {
            return 'docs.reminder.owner.' . hash('sha256', implode('|', [
                (string) $this->ownerType,
                (string) $this->ownerId,
                (string) $this->daysBeforeDue,
                (string) $this->daysAfterOverdue,
            ]));
        }

        if ($this->docId !== null) {
            return 'docs.reminder.doc.' . hash('sha256', implode('|', [
                (string) $this->ownerType,
                (string) $this->ownerId,
                $this->docId,
                (string) $this->daysBeforeDue,
                (string) $this->daysAfterOverdue,
            ]));
        }

        return 'docs.reminder.fan-out.' . hash('sha256', implode('|', [
            (string) $this->daysBeforeDue,
            (string) $this->daysAfterOverdue,
        ]));
    }
}
