<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\LockedSignalContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class ProcessSignalInbox
{
    public function __construct(private IngestSignalEvent $ingest) {}

    /** @return array{processed: int, discarded: int, retried: int, quarantined: int, skipped: int} */
    public function run(int $limit = 100): array
    {
        $limit = max(1, min(1000, $limit));
        $counts = ['processed' => 0, 'discarded' => 0, 'retried' => 0, 'quarantined' => 0, 'skipped' => 0];
        $rows = SignalInbox::query()->forOwner()->where('status', 'pending')
            ->where('available_at', '<=', CarbonImmutable::now())
            ->orderBy('available_at')->orderBy('id')->limit($limit)
            ->get(['id', 'tracked_property_id']);

        foreach ($rows->groupBy('tracked_property_id') as $propertyId => $candidates) {
            $excluded = [];

            $remaining = $candidates->count();

            while ($remaining > 0) {
                $results = $this->processChunk((string) $propertyId, min(8, $remaining), $excluded);

                if ($results === []) {
                    break;
                }

                $remaining -= count($results);

                foreach ($results as $result) {
                    $counts[$result['status']]++;

                    if ($result['status'] === 'skipped' || $result['status'] === 'retried') {
                        $excluded[] = $result['receipt_id'];
                    }
                }
            }
        }

        return $counts;
    }

    public function requeue(string $receiptId): int
    {
        $candidate = SignalInbox::query()->forOwner()->whereKey($receiptId)->where('status', 'quarantined')->first();

        if ($candidate === null) {
            return 0;
        }

        return $candidate->getConnection()->transaction(function () use ($candidate): int {
            $property = TrackedProperty::query()->forOwner()->whereKey($candidate->tracked_property_id)->sharedLock()->firstOrFail();
            $row = SignalInbox::query()->forOwner()->whereKey($candidate->id)->where('status', 'quarantined')->lockForUpdate()->first();

            if ($row === null || $row->payload === null) {
                return 0;
            }

            try {
                app(ReadSignalConsent::class)->lock($property, [], proof: new ConsentProof($row->consent_id, $row->consent_revision));
            } catch (SignalConsentDenied) {
                $this->finish($row, 'discarded', null, 'consent_unavailable');

                return 0;
            }

            $row->update(['status' => 'pending', 'attempts' => 0, 'available_at' => CarbonImmutable::now(), 'processed_at' => null, 'failure_code' => null]);

            return 1;
        });
    }

    /**
     * @param  list<string>  $excluded
     * @return list<array{status: 'processed'|'discarded'|'quarantined'|'skipped'|'retried', receipt_id: string}>
     */
    private function processChunk(string $propertyId, int $limit, array $excluded): array
    {
        $candidate = null;

        try {
            return (new SignalInbox)->getConnection()->transaction(function () use ($propertyId, $limit, $excluded, &$candidate): array {
                $candidate = null;
                $property = TrackedProperty::query()->forOwner()->whereKey($propertyId)->sharedLock()->first();

                if ($property === null) {
                    return [];
                }

                $query = SignalInbox::query()->forOwner()->where('tracked_property_id', $propertyId)->where('status', 'pending')
                    ->where('available_at', '<=', CarbonImmutable::now());

                if ($excluded !== []) {
                    $query->whereNotIn('id', $excluded);
                }

                $rows = $query->orderBy('available_at')->orderBy('id')->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get();
                $proofs = [];

                foreach ($rows as $row) {
                    $proofs[$row->id] = new ConsentProof($row->consent_id, $row->consent_revision);
                }

                return LockedSignalContext::runDeferredBatch(app(ReadSignalConsent::class), $property, $proofs, function (array $contexts) use ($property, $rows, &$candidate): array {
                    $results = [];

                    foreach ($rows as $row) {
                        $candidate = clone $row;

                        $context = $contexts[$row->id] ?? null;
                        $locked = $context === null
                            ? CrossTenantQuery::lockEventKey($property, $row->ingestion_source, $row->idempotency_key, wait: false)
                            : $context->tryLockEvent($property, $row->ingestion_source, $row->idempotency_key);

                        if (! $locked) {
                            $results[] = ['status' => 'skipped', 'receipt_id' => $row->id];

                            continue;
                        }

                        $anonymousId = $row->payload['anonymous_id'] ?? null;

                        if ($context !== null && is_string($anonymousId) && ! $context->tryLockAnonymous($property, $anonymousId)) {
                            $results[] = ['status' => 'skipped', 'receipt_id' => $row->id];

                            continue;
                        }

                        $results[] = ['status' => $this->processLocked($property, $row, $context), 'receipt_id' => $row->id];
                    }

                    return $results;
                });
            }, 3);
        } catch (Throwable $exception) {
            if (! $candidate instanceof SignalInbox) {
                throw $exception;
            }

            return [['status' => $this->retry($candidate), 'receipt_id' => $candidate->id]];
        }
    }

    /** @return 'processed'|'discarded'|'quarantined' */
    private function processLocked(TrackedProperty $property, SignalInbox $row, ?LockedSignalContext $context): string
    {
        try {
            if ($context === null || $row->payload === null || $row->owner_type !== $property->owner_type || $row->owner_id !== $property->owner_id) {
                throw new SignalConsentDenied;
            }

            $event = $this->ingest->handle($property, $row->payload, $row->ingestion_source === SignalEvent::INGESTION_SOURCE_TRUSTED, new ConsentProof($row->consent_id, $row->consent_revision), $context);
        } catch (SignalConsentDenied) {
            $this->finish($row, 'discarded', null, 'consent_unavailable');

            return 'discarded';
        } catch (SignalRetentionExpired) {
            $this->finish($row, 'discarded', null, 'retention_expired');

            return 'discarded';
        } catch (InvalidArgumentException) {
            $this->finish($row, 'quarantined', null, 'invalid_event');

            return 'quarantined';
        }

        $this->finish($row, 'processed', $event->id, null);

        return 'processed';
    }

    private function finish(SignalInbox $row, string $status, ?string $eventId, ?string $failure): void
    {
        $row->update([
            'status' => $status, 'event_id' => $eventId, 'payload' => $status === 'quarantined' ? $row->payload : null,
            'failure_code' => $failure, 'processed_at' => CarbonImmutable::now(),
            'attempts' => $row->attempts + 1,
        ]);
    }

    /** @return 'retried'|'quarantined'|'skipped' */
    private function retry(SignalInbox $candidate): string
    {
        return $candidate->getConnection()->transaction(function () use ($candidate): string {
            $property = TrackedProperty::query()->forOwner()->whereKey($candidate->tracked_property_id)->sharedLock()->first();

            if ($property === null) {
                return 'skipped';
            }

            $row = SignalInbox::query()->forOwner()->whereKey($candidate->id)->where('status', 'pending')
                ->where('attempts', $candidate->attempts)->lock('FOR UPDATE SKIP LOCKED')->first();

            if ($row === null) {
                return 'skipped';
            }

            if ($row->attempts + 1 >= max(1, (int) config('signals.ingestion.batch.max_attempts', 8))) {
                $this->finish($row, 'quarantined', null, 'attempts_exhausted');

                return 'quarantined';
            }

            $row->update([
                'attempts' => $row->attempts + 1,
                'available_at' => CarbonImmutable::now()->addSeconds(min(3600, 2 ** min(11, $row->attempts + 1))),
                'failure_code' => 'processing_failed',
            ]);

            return 'retried';
        });
    }
}
