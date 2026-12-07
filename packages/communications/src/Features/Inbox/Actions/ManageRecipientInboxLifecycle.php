<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Inbox\Actions;

use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Platform\RecipientReferenceGuard;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManageRecipientInboxLifecycle
{
    public function __construct(private RecipientReferenceGuard $recipients, private RecipientSnapshotRowGuard $rows) {}

    /** @param Closure(list<array<string, mixed>>): void $consume */
    public function snapshot(Model $recipient, Closure $consume): void
    {
        $this->transaction($recipient, function (Model $locked) use ($consume): void {
            $batch = [];

            $this->eachRow($this->query($locked)->lockForUpdate(), static function (NotificationInbox $row) use ($consume, &$batch): void {
                $batch[] = $row->attributesToArray();

                if (count($batch) === 100) {
                    $consume($batch);
                    $batch = [];
                }
            });

            if ($batch !== []) {
                $consume($batch);
            }
        });
    }

    public function detach(Model $recipient): void
    {
        $this->transaction($recipient, function (Model $locked): void {
            $this->eachRow($this->query($locked), static function (NotificationInbox $row): void {
                if (! $row->delete()) {
                    throw new RuntimeException('Recipient inbox deletion was cancelled.');
                }
            });
        });
    }

    /** @param iterable<array<string, mixed>> $snapshot */
    public function restore(Model $recipient, iterable $snapshot): void
    {
        $this->transaction($recipient, function (Model $locked) use ($snapshot): void {
            $batch = [];

            foreach ($snapshot as $row) {
                $batch[] = $row;

                if (count($batch) === 100) {
                    $this->restoreBatch($locked, $batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->restoreBatch($locked, $batch);
            }
        });
    }

    /** @param list<array<string, mixed>> $batch */
    private function restoreBatch(Model $recipient, array $batch): void
    {
        $config = NotificationInbox::ownerScopeConfig();
        $candidates = [];

        foreach ($batch as $row) {
            if ($this->rows->matches($recipient, $row, $config)) {
                $candidates[mb_strtolower((string) $row['id'])] ??= $row;
            }
        }

        if ($candidates === []) {
            return;
        }

        $existing = NotificationInbox::forOwner()->whereKey(array_keys($candidates))->orderBy('id')->lockForUpdate()->get(['id', 'recipient_type', 'recipient_id']);
        foreach ($existing as $inbox) {
            if ($inbox->recipient_type !== $recipient->getMorphClass() || (string) $inbox->recipient_id !== (string) $recipient->getKey()) {
                throw new RuntimeException('Recipient inbox restoration conflicts with another recipient.');
            }

            unset($candidates[mb_strtolower((string) $inbox->getKey())]);
        }

        foreach ($candidates as $row) {
            $inbox = new NotificationInbox;
            $inbox->timestamps = false;
            $inbox->fill(array_diff_key($row, array_flip(['id', 'owner_type', 'owner_id', 'recipient_type', 'recipient_id', 'created_at', 'updated_at'])));
            $inbox->recipient()->associate($recipient);
            $inbox->forceFill(array_intersect_key($row, array_flip(['id', 'owner_type', 'owner_id', 'created_at', 'updated_at'])));
            if (! $inbox->save()) {
                throw new RuntimeException('Recipient inbox restoration was cancelled.');
            }
        }
    }

    /**
     * @param  Builder<NotificationInbox>  $query
     * @param  Closure(NotificationInbox): void  $consume
     */
    private function eachRow(Builder $query, Closure $consume): void
    {
        $model = $query->getModel();

        $query->toBase()->chunkById(100, static function (Collection $records) use ($model, $consume): void {
            $preventsLazyLoading = $records->count() > 1 && Model::preventsLazyLoading();

            foreach ($records as $record) {
                $row = $model->newFromBuilder((array) $record);
                $row->preventsLazyLoading = $preventsLazyLoading;
                $consume($row);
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
