<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\AttributionConversionReader;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionInspectionReader;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSeverity;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

/** @return array{affiliate_id: string, attribution_id: string, source_id: string, source_key: string, signal_id: string, occurred_at: CarbonImmutable} */
function inheritedConcurrencyFixture(): array
{
    $affiliate = Affiliate::create([
        'code' => 'INH-RACE-' . Str::upper(Str::random(8)),
        'name' => 'Inherited Concurrency Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
    $now = CarbonImmutable::now()->startOfSecond();
    $attribution = AffiliateAttribution::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'event:inherited-concurrency',
        'cookie_value' => 'inherited-concurrency-' . Str::uuid(),
        'cart_instance' => 'default',
        'first_seen_at' => $now,
        'last_referred_at' => $now,
        'last_seen_at' => $now,
        'last_cookie_seen_at' => $now,
        'expires_at' => $now->addDays(30),
    ]);
    $sourceKey = 'inherited-concurrency:registration:' . Str::uuid();
    $source = app(OutcomePosting::class)->post(
        attributionId: (string) $attribution->getKey(),
        conversionType: 'event_registration',
        businessKey: $sourceKey,
        payload: [
            'dispatch_event' => false,
            'occurred_at' => $now,
            'approved_at' => $now,
            'commission_minor' => 500,
            'subtotal_minor' => 10000,
            'value_minor' => 10000,
            'commission_currency' => 'USD',
        ],
    );
    $signal = AffiliateFraudSignal::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'conversion_id' => $source->conversion?->id,
        'rule_code' => 'INHERITED_CONCURRENCY',
        'risk_points' => 100,
        'severity' => FraudSeverity::High,
        'description' => 'Concurrency fixture signal',
        'status' => FraudSignalStatus::Detected,
        'detected_at' => $now,
    ]);

    return [
        'affiliate_id' => (string) $affiliate->getKey(),
        'attribution_id' => (string) $attribution->getKey(),
        'source_id' => (string) $source->conversion?->id,
        'source_key' => $sourceKey,
        'signal_id' => (string) $signal->getKey(),
        'occurred_at' => $now,
    ];
}

test('inherited posting serializes after a canonical-order fraud confirmation', function (): void {
    $this->useEngine();

    $fixture = inheritedConcurrencyFixture();
    $childKey = 'inherited-concurrency:checkin:' . Str::uuid();

    $results = EngineRace::run([
        'reviewer' => static function (string $workdir) use ($fixture): array {
            DB::beginTransaction();

            try {
                $connectionIdentity = spl_object_id(DB::connection());
                app(ConversionInspectionReader::class)->lock($fixture['source_id'], $connectionIdentity);
                app(AffiliateProfileReader::class)->lock($fixture['affiliate_id'], $connectionIdentity, includeGlobal: true);
                app(AttributionConversionReader::class)->lockForOutcome($fixture['attribution_id'], $connectionIdentity);
                $signal = AffiliateFraudSignal::query()->whereKey($fixture['signal_id'])->lockForUpdate()->firstOrFail();
                $signal->forceFill([
                    'status' => FraudSignalStatus::Confirmed,
                    'confirmed_at' => CarbonImmutable::now(),
                ])->save();
                EngineRace::publishDatabasePid($workdir . '/reviewer.pid');
                EngineRace::awaitBlockedPeer($workdir . '/inheritor.pid');
                DB::commit();

                return ['confirmed' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'inheritor' => static function (string $workdir) use ($fixture, $childKey): array {
            EngineRace::publishDatabasePid($workdir . '/inheritor.pid');
            EngineRace::awaitMarker($workdir . '/reviewer.pid');

            try {
                app(OutcomePosting::class)->postInherited(
                    sourceBusinessKey: $fixture['source_key'],
                    conversionType: 'event_checkin',
                    businessKey: $childKey,
                    payload: [
                        'dispatch_event' => false,
                        'occurred_at' => $fixture['occurred_at']->addDays(31),
                        'approved_at' => $fixture['occurred_at']->addDays(31),
                    ],
                );

                return ['result' => 'created'];
            } catch (InvalidArgumentException $exception) {
                return ['result' => 'invalid_argument', 'message' => $exception->getMessage()];
            }
        },
    ]);

    expect($results['reviewer']['confirmed'] ?? null)->toBeTrue()
        ->and($results['inheritor']['result'] ?? null)->toBe('invalid_argument')
        ->and($results['inheritor']['message'] ?? null)->toContain('disqualified')
        ->and(AffiliateConversion::query()->count())->toBe(1)
        ->and(AffiliateFraudSignal::query()->findOrFail($fixture['signal_id'])->status)->toBe(FraudSignalStatus::Confirmed);
});

test('fraud review serializes after a source-first holder without signal deadlock', function (): void {
    $this->useEngine();

    $fixture = inheritedConcurrencyFixture();

    $results = EngineRace::run([
        'holder' => static function (string $workdir) use ($fixture): array {
            DB::beginTransaction();

            try {
                $connectionIdentity = spl_object_id(DB::connection());
                app(ConversionInspectionReader::class)->lock($fixture['source_id'], $connectionIdentity);
                app(AffiliateProfileReader::class)->lock($fixture['affiliate_id'], $connectionIdentity, includeGlobal: true);
                app(AttributionConversionReader::class)->lockForOutcome($fixture['attribution_id'], $connectionIdentity);
                EngineRace::publishDatabasePid($workdir . '/holder.pid');
                EngineRace::awaitBlockedPeer($workdir . '/reviewer.pid');
                AffiliateFraudSignal::query()->whereKey($fixture['signal_id'])->lockForUpdate()->first();
                DB::commit();

                return ['held' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'reviewer' => static function (string $workdir) use ($fixture): array {
            EngineRace::publishDatabasePid($workdir . '/reviewer.pid');
            EngineRace::awaitMarker($workdir . '/holder.pid');

            try {
                $result = app(FraudReviewApi::class)->execute(
                    $fixture['signal_id'],
                    FraudSignalStatus::Confirmed,
                    'inherited-concurrency-reviewer',
                    null,
                    false,
                );

                return ['ok' => true, 'rejection_error' => $result->linkedRejectionError];
            } catch (Throwable $exception) {
                return ['ok' => false, 'error' => $exception::class . ': ' . $exception->getMessage()];
            }
        },
    ]);

    expect($results['holder']['held'] ?? null)->toBeTrue()
        ->and($results['reviewer']['ok'] ?? null)->toBeTrue()
        ->and($results['reviewer']['rejection_error'] ?? null)->toBeNull()
        ->and(AffiliateFraudSignal::query()->findOrFail($fixture['signal_id'])->status)->toBe(FraudSignalStatus::Confirmed);
});

test('reversal serializes after a source-first holder', function (): void {
    $this->useEngine();

    $fixture = inheritedConcurrencyFixture();

    $results = EngineRace::run([
        'holder' => static function (string $workdir) use ($fixture): array {
            DB::beginTransaction();

            try {
                $connectionIdentity = spl_object_id(DB::connection());
                app(ConversionInspectionReader::class)->lock($fixture['source_id'], $connectionIdentity);
                EngineRace::publishDatabasePid($workdir . '/holder.pid');
                EngineRace::awaitBlockedPeer($workdir . '/reverser.pid');
                app(AffiliateProfileReader::class)->lock($fixture['affiliate_id'], $connectionIdentity, includeGlobal: true);
                DB::commit();

                return ['held' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'reverser' => static function (string $workdir) use ($fixture): array {
            EngineRace::publishDatabasePid($workdir . '/reverser.pid');
            EngineRace::awaitMarker($workdir . '/holder.pid');

            try {
                $conversion = AffiliateConversion::query()->findOrFail($fixture['source_id']);
                $reversal = app(ReverseAffiliateConversion::class)->handle($conversion, 'inherited-concurrency chargeback');

                return ['ok' => true, 'reversal_id' => (string) $reversal->getKey()];
            } catch (Throwable $exception) {
                return ['ok' => false, 'error' => $exception::class . ': ' . $exception->getMessage()];
            }
        },
    ]);

    expect($results['holder']['held'] ?? null)->toBeTrue()
        ->and($results['reverser']['ok'] ?? null)->toBeTrue()
        ->and(AffiliateConversion::query()->findOrFail($fixture['source_id'])->status->equals(ReversedConversion::class))->toBeTrue()
        ->and(AffiliateConversion::query()->where('parent_conversion_id', $fixture['source_id'])->where('conversion_type', 'reversal')->count())->toBe(1);
});

test('inherited posting serializes after a source-first holder', function (): void {
    $this->useEngine();

    $fixture = inheritedConcurrencyFixture();
    $childKey = 'inherited-concurrency:checkin:' . Str::uuid();

    $results = EngineRace::run([
        'holder' => static function (string $workdir) use ($fixture): array {
            DB::beginTransaction();

            try {
                $connectionIdentity = spl_object_id(DB::connection());
                app(ConversionInspectionReader::class)->lock($fixture['source_id'], $connectionIdentity);
                EngineRace::publishDatabasePid($workdir . '/holder.pid');
                EngineRace::awaitBlockedPeer($workdir . '/inheritor.pid');
                app(AffiliateProfileReader::class)->lock($fixture['affiliate_id'], $connectionIdentity, includeGlobal: true);
                app(AttributionConversionReader::class)->lockForOutcome($fixture['attribution_id'], $connectionIdentity);
                DB::commit();

                return ['held' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'inheritor' => static function (string $workdir) use ($fixture, $childKey): array {
            EngineRace::publishDatabasePid($workdir . '/inheritor.pid');
            EngineRace::awaitMarker($workdir . '/holder.pid');

            try {
                $result = app(OutcomePosting::class)->postInherited(
                    sourceBusinessKey: $fixture['source_key'],
                    conversionType: 'event_checkin',
                    businessKey: $childKey,
                    payload: [
                        'dispatch_event' => false,
                        'occurred_at' => $fixture['occurred_at']->addDays(31),
                        'approved_at' => $fixture['occurred_at']->addDays(31),
                    ],
                );

                return ['result' => $result->disposition->value];
            } catch (Throwable $exception) {
                return ['result' => 'error', 'error' => $exception::class . ': ' . $exception->getMessage()];
            }
        },
    ]);

    expect($results['holder']['held'] ?? null)->toBeTrue()
        ->and($results['inheritor']['result'] ?? null)->toBe('created')
        ->and(AffiliateConversion::query()->count())->toBe(2);
});

test('fraud review fails closed when signal linkage changes during review', function (): void {
    $this->useEngine();

    $fixture = inheritedConcurrencyFixture();
    $secondSource = app(OutcomePosting::class)->post(
        attributionId: $fixture['attribution_id'],
        conversionType: 'event_registration',
        businessKey: 'inherited-concurrency:registration:' . Str::uuid(),
        payload: [
            'dispatch_event' => false,
            'occurred_at' => $fixture['occurred_at']->addMinute(),
            'approved_at' => $fixture['occurred_at']->addMinute(),
        ],
    );
    $secondSourceId = (string) $secondSource->conversion?->id;

    $results = EngineRace::run([
        'holder' => static function (string $workdir) use ($fixture, $secondSourceId): array {
            DB::beginTransaction();

            try {
                $connectionIdentity = spl_object_id(DB::connection());
                app(ConversionInspectionReader::class)->lock($fixture['source_id'], $connectionIdentity);
                EngineRace::publishDatabasePid($workdir . '/holder.pid');
                EngineRace::awaitBlockedPeer($workdir . '/reviewer.pid');
                $signal = AffiliateFraudSignal::query()->whereKey($fixture['signal_id'])->lockForUpdate()->firstOrFail();
                $signal->forceFill(['conversion_id' => $secondSourceId])->save();
                DB::commit();

                return ['changed' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'reviewer' => static function (string $workdir) use ($fixture): array {
            EngineRace::publishDatabasePid($workdir . '/reviewer.pid');
            EngineRace::awaitMarker($workdir . '/holder.pid');

            try {
                app(FraudReviewApi::class)->execute(
                    $fixture['signal_id'],
                    FraudSignalStatus::Confirmed,
                    'inherited-concurrency-linkage-reviewer',
                    null,
                    false,
                );

                return ['ok' => true];
            } catch (Throwable $exception) {
                return ['ok' => false, 'error' => $exception::class . ': ' . $exception->getMessage()];
            }
        },
    ]);

    $storedSignal = AffiliateFraudSignal::query()->findOrFail($fixture['signal_id']);

    expect($results['holder']['changed'] ?? null)->toBeTrue()
        ->and($results['reviewer']['ok'] ?? null)->toBeFalse()
        ->and($results['reviewer']['error'] ?? null)->toContain('linkage changed')
        ->and($storedSignal->status)->toBe(FraudSignalStatus::Detected)
        ->and($storedSignal->conversion_id)->toBe($secondSourceId);
});
