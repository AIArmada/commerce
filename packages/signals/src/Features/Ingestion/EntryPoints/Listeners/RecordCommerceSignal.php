<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Listeners;

use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\CommerceSignalTransactionControlFailed;
use AIArmada\Signals\Features\Ingestion\Actions\AttemptCommerceSignalRecording;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventMap;
use AIArmada\Signals\Support\TransactionFailureClassifier;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

final class RecordCommerceSignal
{
    public function __construct(private readonly AttemptCommerceSignalRecording $recordingAttempt) {}

    public function handle(object $event): void
    {
        $mapping = SignalEventMap::for($event::class);

        if ($mapping === null) {
            return;
        }

        $entryLevel = DB::transactionLevel();
        $entryServerTransaction = $this->serverInTransaction();
        $entryPdo = $this->currentPdo();

        if ($entryLevel > 0) {
            try {
                $this->recordingAttempt->inTransaction($event, $mapping);
            } catch (CommerceSignalRecordingFailed $e) {
                CommerceSignalRecordingFailed::reportSafely($e);
                $this->assertTransactionStateRestored($event, $mapping, $entryLevel, $entryServerTransaction, $entryPdo, $e);

                return;
            } catch (DeadlockException $e) {
                throw TransactionFailureClassifier::unwrapForHostRetry($e);
            } catch (CommerceSignalTransactionControlFailed $e) {
                throw TransactionFailureClassifier::unwrapMarkerForHostRetry($e);
            }

            $this->assertTransactionStateRestored($event, $mapping, $entryLevel, $entryServerTransaction, $entryPdo);

            return;
        }

        try {
            $this->recordingAttempt->attempt($event, $mapping);
        } catch (CommerceSignalRecordingFailed $e) {
            CommerceSignalRecordingFailed::reportSafely($e);
            $this->assertTransactionStateRestored($event, $mapping, $entryLevel, $entryServerTransaction, $entryPdo, $e);

            return;
        } catch (CommerceSignalTransactionControlFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->reportUnclassified($event, $mapping, $e);
            $this->assertTransactionStateRestored($event, $mapping, $entryLevel, $entryServerTransaction, $entryPdo, $e);

            return;
        }

        $this->assertTransactionStateRestored($event, $mapping, $entryLevel, $entryServerTransaction, $entryPdo);
    }

    /**
     * @param  array{method: string, arguments: list<array{property: string|null, type: string}>}  $mapping
     */
    private function assertTransactionStateRestored(
        object $event,
        array $mapping,
        int $entryLevel,
        ?bool $entryServerTransaction,
        ?PDO $entryPdo,
        ?Throwable $cause = null,
    ): void {
        $exitLevel = DB::transactionLevel();
        $exitServerTransaction = $this->serverInTransaction();
        $exitPdo = $this->currentPdo();

        if ($exitLevel === $entryLevel
            && $entryServerTransaction !== null
            && $exitServerTransaction !== null
            && $exitServerTransaction === $entryServerTransaction
            && $entryPdo !== null
            && $exitPdo !== null
            && $exitPdo === $entryPdo) {
            return;
        }

        $failure = CommerceSignalRecordingFailed::forAutomaticRecording(
            $event::class,
            (string) ($mapping['method'] ?? 'unknown'),
            'recording',
            array_filter([
                'entry_transaction_level' => $entryLevel,
                'exit_transaction_level' => $exitLevel,
                'entry_server_transaction' => $entryServerTransaction,
                'exit_server_transaction' => $exitServerTransaction,
                'entry_connection_id' => $entryPdo === null ? null : spl_object_id($entryPdo),
                'exit_connection_id' => $exitPdo === null ? null : spl_object_id($exitPdo),
            ], static fn (mixed $value): bool => $value !== null),
            $cause ?? new RuntimeException('Database transaction state changed during automatic signal recording.'),
        );

        throw $failure;
    }

    private function serverInTransaction(): ?bool
    {
        try {
            return DB::getPdo()->inTransaction();
        } catch (Throwable) {
            return null;
        }
    }

    private function currentPdo(): ?PDO
    {
        try {
            $pdo = DB::getPdo();
        } catch (Throwable) {
            return null;
        }

        return $pdo instanceof PDO ? $pdo : null;
    }

    /**
     * @param  array{method: string, arguments: list<array{property: string|null, type: string}>}  $mapping
     */
    private function reportUnclassified(object $event, array $mapping, Throwable $e): void
    {
        CommerceSignalRecordingFailed::reportSafely(
            CommerceSignalRecordingFailed::forAutomaticRecording(
                $event::class,
                (string) ($mapping['method'] ?? 'unknown'),
                'recording',
                [],
                $e,
            )
        );
    }
}
