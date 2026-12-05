<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Inbox\Actions;

use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Platform\RecipientReferenceGuard;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManageRecipientInboxLifecycle
{
    public function __construct(private RecipientReferenceGuard $recipients, private RecipientSnapshotRowGuard $rows) {}

    /** @return list<array<string, mixed>> */
    public function snapshot(Model $recipient): array
    {
        return $this->transaction($recipient, fn (Model $locked): array => array_values($this->query($locked)->get()->map(static fn (NotificationInbox $row): array => $row->attributesToArray())->all()));
    }

    public function detach(Model $recipient): void
    {
        $this->transaction($recipient, function (Model $locked): void {
            foreach ($this->query($locked)->lazyById(100) as $row) {
                if (! $row->delete()) {
                    throw new RuntimeException('Recipient inbox deletion was cancelled.');
                }
            }
        });
    }

    /** @param  list<array<string, mixed>> $snapshot */
    public function restore(Model $recipient, array $snapshot): void
    {
        $this->transaction($recipient, function (Model $locked) use ($snapshot): void {
            foreach ($snapshot as $row) {
                if (! $this->rows->matches($locked, $row, NotificationInbox::ownerScopeConfig()) || NotificationInbox::forOwner()->whereKey($row['id'])->exists()) {
                    continue;
                }

                $inbox = new NotificationInbox;
                $inbox->timestamps = false;
                $inbox->fill(array_diff_key($row, array_flip(['id', 'owner_type', 'owner_id', 'recipient_type', 'recipient_id', 'created_at', 'updated_at'])));
                $inbox->recipient()->associate($locked);
                $inbox->forceFill(array_intersect_key($row, array_flip(['id', 'owner_type', 'owner_id', 'created_at', 'updated_at'])));
                if (! $inbox->save()) {
                    throw new RuntimeException('Recipient inbox restoration was cancelled.');
                }
            }
        });
    }

    /** @return Builder<NotificationInbox> */
    private function query(Model $recipient): Builder
    {
        return NotificationInbox::forOwner()->where('recipient_type', $recipient->getMorphClass())->where('recipient_id', $recipient->getKey());
    }

    /**
     * @template T
     *
     * @param  callable(Model): T  $operation
     * @return T
     */
    private function transaction(Model $recipient, callable $operation): mixed
    {
        $connection = $recipient->getConnection();
        if ($connection !== (new NotificationInbox)->getConnection()) {
            throw new InvalidArgumentException('Recipient and inbox records must share a database connection.');
        }

        return $connection->transaction(fn () => $operation($this->recipients->resolve($recipient, lockForUpdate: true)));
    }
}
