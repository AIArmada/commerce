<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\TrustedSignalAcceptance;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

it('commits only one receipt and event across independent concurrent producers and workers', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Inbox race');
    $id = $property->id;
    $token = app(ManageSignalConsent::class)->grant($id, 'race-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.race', 'idempotency_key' => 'race-event', 'consent_token' => $token, 'anonymous_id' => 'race-visitor', 'session_identifier' => 'race-session'];
    $accept = static fn (): array => app(AcceptSignalInbox::class)->accept(TrackedProperty::query()->findOrFail($id), $payload, false);
    $receipts = EngineRace::run(['a' => $accept, 'b' => $accept]);

    expect($receipts['a']['receipt_id'])->toBe($receipts['b']['receipt_id'])
        ->and(SignalInbox::query()->count())->toBe(1);

    $consume = static fn (): array => app(ProcessSignalInbox::class)->run();
    EngineRace::run(['a' => $consume, 'b' => $consume]);

    expect(SignalInbox::query()->sole()->status)->toBe('processed')
        ->and($property->events()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(1);

    $project = static fn (): array => app(ProcessSignalProjections::class)->run();
    EngineRace::run(['a' => $project, 'b' => $project]);

    expect(SignalProjectionWork::query()->count())->toBe(0)
        ->and(SignalDailyMetric::query()->sole()->events)->toBe(1);
});

it('rolls back partial worker writes and recovers a quarantined receipt without duplicate contributions', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Inbox recovery');
    $id = $property->id;
    $token = app(ManageSignalConsent::class)->grant($id, 'recovery-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.recovery', 'idempotency_key' => 'recovery-event', 'consent_token' => $token];
    $receipt = app(AcceptSignalInbox::class)->accept($property, $payload, false);
    config()->set('signals.ingestion.batch.max_attempts', 1);
    $failed = false;

    DB::connection()->beforeExecuting(static function (string $query, array $bindings) use (&$failed): void {
        if (! $failed && str_contains($query, 'signal_inbox') && str_starts_with($query, 'update') && in_array('processed', $bindings, true)) {
            $failed = true;

            throw new RuntimeException('Injected receipt-commit failure.');
        }
    });

    $worker = app(ProcessSignalInbox::class);
    expect($worker->run()['quarantined'])->toBe(1)
        ->and($failed)->toBeTrue()
        ->and($property->events()->count())->toBe(0)
        ->and(SignalProjectionWork::query()->count())->toBe(0)
        ->and(SignalInbox::query()->sole()->attempts)->toBe(1)
        ->and(SignalInbox::query()->sole()->status)->toBe('quarantined')
        ->and(SignalInbox::query()->sole()->payload)->not->toBeNull();

    expect($worker->requeue((string) $receipt['receipt_id']))->toBe(1)
        ->and($worker->run()['processed'])->toBe(1)
        ->and($worker->run()['processed'])->toBe(0)
        ->and($property->events()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(1)
        ->and(SignalInbox::query()->sole()->payload)->toBeNull();
});

it('preserves the first durable receipt across immediate and deferred ingestion', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Cross-mode idempotency');
    $id = $property->id;
    $consent = app(ManageSignalConsent::class);
    $token = $consent->grant($id, 'first-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $other = $consent->grant($id, 'other-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.original', 'idempotency_key' => 'cross-mode', 'consent_token' => $token];
    $receipt = app(AcceptSignalInbox::class)->accept($property, $payload, false);

    expect(fn () => app(IngestSignalEvent::class)->handle($property, [...$payload, 'event_name' => 'custom.changed'], false))->toThrow(ConflictHttpException::class)
        ->and(fn () => app(IngestSignalEvent::class)->handle($property, [...$payload, 'consent_token' => $other], false))->toThrow(SignalConsentDenied::class)
        ->and($property->events()->count())->toBe(0)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->sole()->event_name)->toBe('custom.original')
        ->and(app(AcceptSignalInbox::class)->accept($property, $payload, false)['receipt_id'])->toBe($receipt['receipt_id'])
        ->and(app(IngestSignalEvent::class)->handle($property, $payload, false)->id)->toBe($property->events()->sole()->id)
        ->and(SignalProjectionWork::query()->count())->toBe(1);
});

it('serializes competing immediate and deferred producers under the same event key', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Cross-mode race');
    $id = $property->id;
    $token = app(ManageSignalConsent::class)->grant($id, 'race-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.deferred', 'idempotency_key' => 'cross-mode-race', 'consent_token' => $token];
    $results = EngineRace::run([
        'deferred' => static fn (): array => app(AcceptSignalInbox::class)->accept(TrackedProperty::query()->findOrFail($id), $payload, false),
        'immediate' => static function () use ($id, $payload): array {
            try {
                app(IngestSignalEvent::class)->handle(TrackedProperty::query()->findOrFail($id), [...$payload, 'event_name' => 'custom.immediate'], false);

                return ['reserved' => false];
            } catch (ConflictHttpException) {
                return ['reserved' => true];
            }
        },
    ]);

    app(ProcessSignalInbox::class)->run();

    expect($results['immediate']['reserved'])->toBe(! $results['deferred']['duplicate'])
        ->and($property->events()->count())->toBe(1)
        ->and($property->events()->sole()->event_name)->toBe($results['immediate']['reserved'] ? 'custom.deferred' : 'custom.immediate')
        ->and(SignalProjectionWork::query()->count())->toBe(1);
});

it('recovers a committed receipt after the worker is killed before its transaction commits', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Inbox process crash');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'crash-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $receipt = app(AcceptSignalInbox::class)->accept($property, [
        'event_name' => 'custom.crash', 'idempotency_key' => 'crash-event', 'consent_token' => $token,
        'anonymous_id' => 'crash-visitor', 'session_identifier' => 'crash-session',
    ], false);

    foreach (DB::getConnections() as $name => $connection) {
        expect($connection->transactionLevel())->toBe(0);
        DB::disconnect((string) $name);
    }

    $pid = pcntl_fork();
    expect($pid)->not->toBe(-1);

    if ($pid === 0) {
        foreach (array_keys(config('database.connections', [])) as $connection) {
            DB::purge((string) $connection);
        }

        DB::connection()->beforeExecuting(static function (string $query, array $bindings): void {
            if (str_contains($query, 'signal_inbox') && str_starts_with($query, 'update') && in_array('processed', $bindings, true)) {
                posix_kill(getmypid(), SIGKILL);
            }
        });

        app(ProcessSignalInbox::class)->run();
        exit(2);
    }

    $status = 0;
    $deadline = microtime(true) + 30;

    while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
        if (microtime(true) > $deadline) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);

            throw new RuntimeException('Crash worker did not reach the receipt commit boundary.');
        }

        usleep(10000);
    }

    expect(pcntl_wifsignaled($status))->toBeTrue()
        ->and(pcntl_wtermsig($status))->toBe(SIGKILL);

    $pending = DB::transaction(static fn (): SignalInbox => SignalInbox::query()->whereKey($receipt['receipt_id'])->lockForUpdate()->firstOrFail());
    expect($pending->status)->toBe('pending')
        ->and($pending->attempts)->toBe(0)
        ->and($pending->payload)->not->toBeNull()
        ->and($property->events()->count())->toBe(0)
        ->and($property->identities()->count())->toBe(0)
        ->and($property->sessions()->count())->toBe(0)
        ->and(SignalProjectionWork::query()->count())->toBe(0);

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(0)
        ->and($property->events()->count())->toBe(1)
        ->and($property->identities()->count())->toBe(1)
        ->and($property->sessions()->count())->toBe(1)
        ->and(app(ProcessSignalProjections::class)->run()['processed'])->toBe(1)
        ->and(SignalDailyMetric::query()->sole()->events)->toBe(1)
        ->and(SignalInbox::query()->sole()->status)->toBe('processed');
});

it('commits concurrent reversed batches in canonical key order with original receipt ordering', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Inbox batch lock order');
    $id = $property->id;
    $token = app(ManageSignalConsent::class)->grant($id, 'batch-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $a = ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-a', 'consent_token' => $token];
    $b = ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-b', 'consent_token' => $token];
    $accept = static fn (array $payloads): array => app(AcceptSignalInbox::class)->acceptBatch(TrackedProperty::query()->findOrFail($id), $payloads, false);
    $receipts = EngineRace::run([
        'forward' => static fn (): array => $accept([$a, $b]),
        'reverse' => static fn (): array => $accept([$b, $a]),
    ]);

    expect($receipts['forward'][0]['receipt_id'])->toBe($receipts['reverse'][1]['receipt_id'])
        ->and($receipts['forward'][1]['receipt_id'])->toBe($receipts['reverse'][0]['receipt_id'])
        ->and($receipts['forward'][0]['receipt_id'])->not->toBe($receipts['forward'][1]['receipt_id'])
        ->and(SignalInbox::query()->count())->toBe(2)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2)
        ->and($property->events()->count())->toBe(2)
        ->and(app(ProcessSignalProjections::class)->run()['processed'])->toBe(2);
});

it('does not durably acknowledge a batch when an unexpected failure follows the bulk insert', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Inbox batch atomic commit');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'batch-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payloads = [
        ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-a', 'consent_token' => $token],
        ['event_name' => 'custom.batch', 'idempotency_key' => 'batch-b', 'consent_token' => $token],
    ];
    $failed = false;

    DB::listen(static function (QueryExecuted $query) use (&$failed): void {
        if (! $failed && str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'signal_inbox') && in_array('batch-b', $query->bindings, true)) {
            $failed = true;

            throw new RuntimeException('Injected batch insert failure.');
        }
    });

    $accept = app(AcceptSignalInbox::class);
    expect(fn () => $accept->acceptBatch($property, $payloads, false))->toThrow(RuntimeException::class, 'Injected batch insert failure.')
        ->and($failed)->toBeTrue()
        ->and(SignalInbox::query()->count())->toBe(0);

    $receipts = $accept->acceptBatch($property, $payloads, false);
    expect($receipts[0]['status'])->toBe('pending')
        ->and($receipts[1]['status'])->toBe('pending')
        ->and($receipts[0]['duplicate'])->toBeFalse()
        ->and($receipts[1]['duplicate'])->toBeFalse()
        ->and(SignalInbox::query()->count())->toBe(2);
});

it('resolves mixed batch grants independently and never exposes a receipt from another subject', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Mixed batch grants');
    $consent = app(ManageSignalConsent::class);
    $first = $consent->grant($property->id, 'first', ['analytics'], CarbonImmutable::now()->addDay());
    $second = $consent->grant($property->id, 'second', ['analytics'], CarbonImmutable::now()->addDay());
    $expired = $consent->grant($property->id, 'expired', ['analytics'], CarbonImmutable::now()->addDay());
    $consent->withdraw($property->id, 'expired');
    $base = ['event_name' => 'custom.mixed'];
    $accept = app(AcceptSignalInbox::class);
    $receipts = $accept->acceptBatch($property, [
        $base + ['idempotency_key' => 'a', 'consent_token' => $first],
        $base + ['idempotency_key' => 'b', 'consent_token' => $second],
        $base + ['idempotency_key' => 'a', 'consent_token' => $second],
        $base + ['idempotency_key' => 'c', 'consent_token' => $expired],
        $base + ['idempotency_key' => 'd', 'consent_token' => $first, 'consent_revision' => str_repeat('0', 64)],
        $base + ['idempotency_key' => 'b', 'consent_token' => $second],
    ], false);

    expect($receipts[0]['status'])->toBe('pending')
        ->and($receipts[1]['status'])->toBe('pending')
        ->and($receipts[2])->toBe(['status' => 'rejected', 'code' => 'consent_denied'])
        ->and($receipts[3])->toBe(['status' => 'rejected', 'code' => 'consent_denied'])
        ->and($receipts[4])->toBe(['status' => 'rejected', 'code' => 'consent_denied'])
        ->and($receipts[5]['duplicate'])->toBeTrue()
        ->and($receipts[5]['receipt_id'])->toBe($receipts[1]['receipt_id'])
        ->and(SignalInbox::query()->count())->toBe(2)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2)
        ->and($property->events()->count())->toBe(2);
});

it('claims the next available receipt while another worker holds the oldest receipt row lock', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Disjoint worker claims');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'claim-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $first = $accept->accept($property, ['event_name' => 'custom.claim', 'idempotency_key' => 'first', 'consent_token' => $token], false);
    $second = $accept->accept($property, ['event_name' => 'custom.claim', 'idempotency_key' => 'second', 'consent_token' => $token], false);
    $await = static function (string $path): void {
        $deadline = microtime(true) + 15;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Receipt lock barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'locked' => static function (string $dir) use ($property, $first, $await): bool {
            return DB::transaction(static function () use ($dir, $property, $first, $await): bool {
                TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
                $row = SignalInbox::query()->forOwner()->whereKey($first['receipt_id'])->lockForUpdate()->firstOrFail();
                file_put_contents($dir . '/receipt-locked', '1');
                $await($dir . '/receipt-processed');

                return $row->fresh()->status === 'pending';
            });
        },
        'other' => static function (string $dir) use ($await): array {
            $await($dir . '/receipt-locked');
            $result = app(ProcessSignalInbox::class)->run(1);
            file_put_contents($dir . '/receipt-processed', '1');

            return $result;
        },
    ]);

    expect($results['locked'])->toBeTrue()
        ->and($results['other']['processed'])->toBe(1)
        ->and(SignalInbox::query()->findOrFail($second['receipt_id'])->status)->toBe('processed')
        ->and(SignalInbox::query()->findOrFail($first['receipt_id'])->status)->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(2);
});

it('rolls back a whole worker chunk before retrying only the receipt whose write failed', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Chunk rollback');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'chunk-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $accept = app(AcceptSignalInbox::class);
    $receipts = $accept->acceptBatch($property, [
        ['event_name' => 'custom.chunk', 'idempotency_key' => 'chunk-a', 'consent_token' => $token, 'anonymous_id' => 'chunk-visitor', 'session_identifier' => 'chunk-session'],
        ['event_name' => 'custom.chunk', 'idempotency_key' => 'chunk-b', 'consent_token' => $token, 'anonymous_id' => 'chunk-visitor', 'session_identifier' => 'chunk-session'],
    ], false);
    SignalInbox::query()->whereKey($receipts[0]['receipt_id'])->update(['available_at' => CarbonImmutable::now()->subSecond()]);
    config()->set('signals.ingestion.batch.max_attempts', 1);
    $failed = false;
    $allowSecondWrite = false;
    $firstWriteCount = 0;
    $firstId = $receipts[0]['receipt_id'];
    $secondId = $receipts[1]['receipt_id'];

    DB::connection()->beforeExecuting(static function (string $query, array $bindings) use (&$failed, &$allowSecondWrite, &$firstWriteCount, $firstId, $secondId): void {
        if (str_starts_with($query, 'update') && str_contains($query, 'signal_inbox') && in_array('processed', $bindings, true) && in_array($firstId, $bindings, true)) {
            $firstWriteCount++;
        }

        if (! $allowSecondWrite && str_starts_with($query, 'update') && str_contains($query, 'signal_inbox') && in_array('processed', $bindings, true) && in_array($secondId, $bindings, true)) {
            $failed = true;

            throw new RuntimeException('Injected second receipt write failure.');
        }
    });

    $worker = app(ProcessSignalInbox::class);
    $result = $worker->run(2);

    expect($failed)->toBeTrue()
        ->and($firstWriteCount)->toBe(2)
        ->and($result['quarantined'])->toBe(1)
        ->and($result['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(1)
        ->and(SignalInbox::query()->findOrFail($receipts[0]['receipt_id'])->attempts)->toBe(1)
        ->and(SignalInbox::query()->findOrFail($secondId)->attempts)->toBe(1)
        ->and(SignalInbox::query()->findOrFail($secondId)->status)->toBe('quarantined');

    expect($worker->requeue($secondId))->toBe(1);

    $allowSecondWrite = true;

    expect($worker->run()['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(2)
        ->and($property->identities()->count())->toBe(1)
        ->and($property->sessions()->count())->toBe(1)
        ->and(SignalProjectionWork::query()->count())->toBe(2);
});

it('revalidates each receipt proof independently within a locked worker chunk', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Worker proof batch');
    $consent = app(ManageSignalConsent::class);
    $first = $consent->grant($property->id, 'first', ['analytics'], CarbonImmutable::now()->addDay());
    $second = $consent->grant($property->id, 'second', ['analytics'], CarbonImmutable::now()->addDay());
    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, [
        ['event_name' => 'custom.proof', 'idempotency_key' => 'first', 'consent_token' => $first],
        ['event_name' => 'custom.proof', 'idempotency_key' => 'second', 'consent_token' => $second],
        ['event_name' => 'custom.proof', 'idempotency_key' => 'third', 'consent_token' => $first],
    ], false);
    SignalInbox::query()->whereKey($receipts[1]['receipt_id'])->update(['consent_revision' => str_repeat('0', 64)]);
    $result = app(ProcessSignalInbox::class)->run();

    expect($result['processed'])->toBe(2)
        ->and($result['discarded'])->toBe(1)
        ->and(SignalInbox::query()->findOrFail($receipts[1]['receipt_id'])->status)->toBe('discarded')
        ->and(SignalInbox::query()->findOrFail($receipts[1]['receipt_id'])->payload)->toBeNull()
        ->and($property->events()->count())->toBe(2)
        ->and(SignalProjectionWork::query()->count())->toBe(2);
});

it('accepts trusted host events durably inside their source transaction without replaying unconsented facts', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Trusted host acceptance');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'host-subject', ['analytics'], CarbonImmutable::now()->addDay());
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $acceptance = app(TrustedSignalAcceptance::class);
    $payload = ['event_name' => 'custom.host', 'idempotency_key' => 'host-fact', 'source_event_id' => 'host-fact'];

    expect(fn () => $acceptance->acceptTrusted($property->id, $payload))->toThrow(SignalConsentDenied::class)
        ->and(SignalInbox::query()->count())->toBe(0);

    expect(fn () => DB::transaction(function () use ($acceptance, $property, $payload, $token): void {
        $acceptance->acceptTrusted($property->id, [...$payload, 'consent_token' => $token]);

        throw new RuntimeException('Source rollback.');
    }))->toThrow(RuntimeException::class, 'Source rollback.')
        ->and(SignalInbox::query()->count())->toBe(0);

    $receipt = $acceptance->acceptTrusted($property->id, [...$payload, 'consent_token' => $token]);
    expect($receipt['status'])->toBe('pending')
        ->and(SignalInbox::query()->sole()->payload)->not->toHaveKey('consent_token')
        ->and($property->events()->count())->toBe(0)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->sole()->ingestion_source)->toBe('trusted')
        ->and($property->events()->sole()->source_event_id)->toBe('host-fact');
});

it('isolates a recoverable host acceptance failure without discarding the surrounding transaction', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Optional trusted acceptance');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'host-subject', ['analytics'], CarbonImmutable::now()->addDay());
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    $acceptance = app(TrustedSignalAcceptance::class);
    $payload = ['event_name' => 'custom.host', 'idempotency_key' => 'optional-host-fact', 'source_event_id' => 'optional-host-fact'];

    expect($acceptance->tryAcceptTrusted($property->id, $payload))->toBeNull()
        ->and(SignalInbox::query()->count())->toBe(0);

    $failed = false;
    DB::connection()->beforeExecuting(static function (string $query) use (&$failed): void {
        if (! $failed && str_starts_with($query, 'insert') && str_contains($query, 'signal_inbox')) {
            $failed = true;

            throw new RuntimeException('Injected optional acceptance failure.');
        }
    });

    DB::transaction(function () use ($acceptance, $property, $payload, $token): void {
        $level = DB::transactionLevel();
        expect($acceptance->tryAcceptTrusted($property->id, [...$payload, 'consent_token' => $token]))->toBeNull()
            ->and(DB::transactionLevel())->toBe($level)
            ->and(SignalInbox::query()->count())->toBe(0);

        $property->update(['name' => 'Host committed independently']);
    });

    expect($failed)->toBeTrue()
        ->and($property->fresh()->name)->toBe('Host committed independently')
        ->and(SignalInbox::query()->count())->toBe(0);
});

it('processes an unrelated actor without waiting on a locked anonymous identity', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Nonblocking worker identity');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'identity-lock-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $receipts = app(AcceptSignalInbox::class)->acceptBatch($property, [
        ['event_name' => 'custom.lock', 'idempotency_key' => 'held', 'anonymous_id' => 'held-actor', 'consent_token' => $token],
        ['event_name' => 'custom.lock', 'idempotency_key' => 'free', 'anonymous_id' => 'free-actor', 'consent_token' => $token],
    ], false);
    $consentId = SignalInbox::query()->findOrFail($receipts[0]['receipt_id'])->consent_id;
    $await = static function (string $path): void {
        $deadline = microtime(true) + 15;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Identity lock barrier timed out.');
            }

            usleep(1000);
        }
    };

    $results = EngineRace::run([
        'locked' => static function (string $dir) use ($property, $consentId, $await): bool {
            return DB::transaction(static function () use ($dir, $property, $consentId, $await): bool {
                CrossTenantQuery::lockAnonymousIdentity($property, $consentId, 'held-actor');
                file_put_contents($dir . '/identity-locked', '1');
                $await($dir . '/free-processed');

                return true;
            });
        },
        'other' => static function (string $dir) use ($await): array {
            $await($dir . '/identity-locked');
            $result = app(ProcessSignalInbox::class)->run(2);
            file_put_contents($dir . '/free-processed', '1');

            return $result;
        },
    ]);

    expect($results['other']['processed'])->toBe(1)
        ->and($results['other']['skipped'])->toBe(1)
        ->and(SignalInbox::query()->findOrFail($receipts[0]['receipt_id'])->attempts)->toBe(0)
        ->and(SignalInbox::query()->findOrFail($receipts[0]['receipt_id'])->status)->toBe('pending')
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($property->events()->count())->toBe(2);
});

it('reuses only transaction-level advisory locks actually acquired for the deferred receipt', function (): void {
    $this->useEngine();
    $property = $this->engineProperty('Deferred lock reuse');
    $token = app(ManageSignalConsent::class)->grant($property->id, 'deferred-lock-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.lock', 'idempotency_key' => 'deferred-lock', 'anonymous_id' => 'deferred-actor', 'consent_token' => $token];
    app(AcceptSignalInbox::class)->accept($property, $payload, false);
    $calls = [];

    DB::listen(static function (QueryExecuted $query) use (&$calls): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock') || str_contains($query->sql, 'pg_try_advisory_xact_lock')) {
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && (str_contains($binding, 'signals:event') || str_contains($binding, 'signals:anonymous'))) {
                    $calls[] = $query->sql;
                }
            }
        }
    });

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1)
        ->and($calls)->toHaveCount(2)
        ->and($calls[0])->toContain('pg_try_advisory_xact_lock')
        ->and($calls[1])->toContain('pg_try_advisory_xact_lock')
        ->and($property->events()->count())->toBe(1);
});
