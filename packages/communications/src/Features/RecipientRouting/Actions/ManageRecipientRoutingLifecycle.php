<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Actions;

use AIArmada\Communications\Features\RecipientRouting\Data\RecipientRoutingSnapshot;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationDestination;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Platform\RecipientReferenceGuard;
use AIArmada\Communications\Platform\RecipientSnapshotRowGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManageRecipientRoutingLifecycle
{
    public function __construct(private RecipientReferenceGuard $recipients, private RecipientSnapshotRowGuard $rows) {}

    public function snapshot(Model $recipient): RecipientRoutingSnapshot
    {
        return $this->transaction($recipient, fn (Model $locked): RecipientRoutingSnapshot => new RecipientRoutingSnapshot(
            $this->base($locked)->first()?->attributesToArray(),
            array_values($this->destinations($locked)->get()->map(static fn (CommunicationDestination $row): array => $row->attributesToArray())->all()),
        ));
    }

    public function detach(Model $recipient): void
    {
        $this->transaction($recipient, function (Model $locked): void {
            foreach ($this->base($locked)->lazyById(100) as $row) {
                if (! $row->delete()) {
                    throw new RuntimeException('Recipient preference deletion was cancelled.');
                }
            }

            foreach ($this->destinations($locked)->lazyById(100) as $row) {
                if (! $row->delete()) {
                    throw new RuntimeException('Recipient destination deletion was cancelled.');
                }
            }
        });
    }

    public function restore(Model $recipient, RecipientRoutingSnapshot $snapshot): void
    {
        $this->transaction($recipient, function (Model $locked) use ($snapshot): void {
            $row = $snapshot->basePreference;
            if ($row !== null && $this->rows->matches($locked, $row, CommunicationPreference::ownerScopeConfig())
                && ($row['channel'] ?? null) === null && ($row['category'] ?? null) === null
                && ($row['scope_type'] ?? null) === null && ($row['scope_key'] ?? null) === null
                && ! $this->base($locked)->exists() && ! CommunicationPreference::forOwner()->whereKey($row['id'])->exists()) {
                $preference = new CommunicationPreference;
                $preference->timestamps = false;
                $preference->fill(array_diff_key($row, array_flip(['id', 'owner_type', 'owner_id', 'recipient_type', 'recipient_id', 'created_at', 'updated_at'])));
                $preference->recipient()->associate($locked);
                $preference->forceFill(array_intersect_key($row, array_flip(['id', 'owner_type', 'owner_id', 'created_at', 'updated_at'])));
                if (! $preference->save()) {
                    throw new RuntimeException('Recipient preference restoration was cancelled.');
                }
            }

            $config = CommunicationDestination::ownerScopeConfig();
            foreach (array_chunk($snapshot->destinations, 100) as $batch) {
                $candidates = [];
                foreach ($batch as $row) {
                    if ($this->rows->matches($locked, $row, $config)) {
                        $candidates[mb_strtolower((string) $row['id'])] ??= $row;
                    }
                }

                if ($candidates === []) {
                    continue;
                }

                $existing = CommunicationDestination::forOwner()->whereKey(array_keys($candidates))->orderBy('id')->lockForUpdate()->get(['id', 'recipient_type', 'recipient_id']);
                foreach ($existing as $destination) {
                    if ($destination->recipient_type !== $locked->getMorphClass() || (string) $destination->recipient_id !== (string) $locked->getKey()) {
                        throw new RuntimeException('Recipient destination restoration conflicts with another recipient.');
                    }

                    unset($candidates[mb_strtolower((string) $destination->getKey())]);
                }

                foreach ($candidates as $row) {
                    $destination = new CommunicationDestination;
                    $destination->timestamps = false;
                    $destination->fill(array_diff_key($row, array_flip(['id', 'owner_type', 'owner_id', 'recipient_type', 'recipient_id', 'status', 'created_at', 'updated_at', 'address', 'external_id'])));
                    $destination->recipient()->associate($locked);
                    $destination->forceFill(array_intersect_key($row, array_flip(['id', 'owner_type', 'owner_id', 'status', 'created_at', 'updated_at'])));
                    if (! $destination->save()) {
                        throw new RuntimeException('Recipient destination restoration was cancelled.');
                    }
                }
            }
        });
    }

    /** @return Builder<CommunicationPreference> */
    private function base(Model $recipient): Builder
    {
        return CommunicationPreference::forOwner()
            ->where('recipient_type', $recipient->getMorphClass())
            ->where('recipient_id', $recipient->getKey())
            ->whereNull('channel')->whereNull('category')->whereNull('scope_type')->whereNull('scope_key');
    }

    /** @return Builder<CommunicationDestination> */
    private function destinations(Model $recipient): Builder
    {
        return CommunicationDestination::forOwner()->where('recipient_type', $recipient->getMorphClass())->where('recipient_id', $recipient->getKey());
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
        if ($connection !== (new CommunicationPreference)->getConnection() || $connection !== (new CommunicationDestination)->getConnection()) {
            throw new InvalidArgumentException('Recipient and routing records must share a database connection.');
        }

        return $connection->transaction(fn () => $operation($this->recipients->resolve($recipient, lockForUpdate: true)));
    }
}
