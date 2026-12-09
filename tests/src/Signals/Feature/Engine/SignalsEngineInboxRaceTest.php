<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\AcceptSignalInbox;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\Features\Reporting\Models\SignalDailyMetric;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Carbon\CarbonImmutable;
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
