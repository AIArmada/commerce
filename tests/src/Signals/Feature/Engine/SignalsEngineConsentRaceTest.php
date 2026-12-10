<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngineTestCase;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalSubject;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\EngineRace;

uses(SignalsEngineTestCase::class);

it('serializes an accepted event against consent withdrawal or erasure and denies replay', function (string $decision): void {
    $this->useEngine();
    $property = $this->engineProperty('Consent Race');
    $propertyId = (string) $property->id;
    $token = app(ManageSignalConsent::class)->grant($propertyId, 'race-subject', ['analytics'], CarbonImmutable::now()->addDay());
    $payload = ['event_name' => 'custom.consent-race', 'consent_token' => $token, 'anonymous_id' => 'race-visitor', 'session_identifier' => 'race-session'];

    $results = EngineRace::run([
        'ingest' => static function (string $workdir) use ($propertyId, $payload): array {
            DB::beginTransaction();

            try {
                app(IngestSignalEvent::class)->handle(TrackedProperty::query()->findOrFail($propertyId), $payload, false);
                file_put_contents($workdir . '/holding', '1');
                $deadline = microtime(true) + 60;

                while (is_file($workdir . '/attempting') === false) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Consent race decision did not reach its lock.');
                    }

                    usleep(1000);
                }

                DB::commit();

                return ['accepted' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'decision' => static function (string $workdir) use ($propertyId, $decision): array {
            $deadline = microtime(true) + 60;

            while (is_file($workdir . '/holding') === false) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Consent race ingestion did not hold its transaction.');
                }

                usleep(1000);
            }

            DB::connection()->beforeExecuting(static function (string $query, array $bindings) use ($workdir, $propertyId): void {
                if (str_contains(mb_strtolower($query), 'for update') && in_array($propertyId, $bindings, true)) {
                    file_put_contents($workdir . '/attempting', '1');
                }
            });

            if ($decision === 'withdraw') {
                app(ManageSignalConsent::class)->withdraw($propertyId, 'race-subject');
            } else {
                app(ManageSignalSubject::class)->delete($propertyId, 'race-subject');
            }

            return ['completed' => true];
        },
    ]);

    expect($results['ingest']['accepted'])->toBeTrue()
        ->and($results['decision']['completed'])->toBeTrue()
        ->and($property->events()->count())->toBe($decision === 'withdraw' ? 1 : 0);
    expect(fn () => app(IngestSignalEvent::class)->handle($property, $payload, false))->toThrow(SignalConsentDenied::class);

    if ($decision === 'delete') {
        expect($property->sessions()->count())->toBe(0)
            ->and($property->identities()->count())->toBe(0);
    }
})->with(['withdraw', 'delete']);
