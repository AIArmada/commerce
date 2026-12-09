<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardSourceCorrectionStatus;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\AdvanceRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\InvalidateRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecheckRewardSourceAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecordRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Points\Actions\CreditRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\DebitRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ExpireRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\RefundRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ReleaseRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ReserveRewardPointsAction;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardReservationResolver;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerWorkerDb;
use AIArmada\Rewards\Tests\Support\RewardRaceWorkerBoot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$options = getopt('', [
    'database:',
    'mode:',
    'ready-dir:',
    'slot:',
]);

$fail = static function (string $message): never {
    echo json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR) . "\n";

    exit(1);
};

$database = (string) ($options['database'] ?? '');
$mode = (string) ($options['mode'] ?? '');
$readyDir = (string) ($options['ready-dir'] ?? '');
$slot = (int) ($options['slot'] ?? -1);

if (preg_match('/^share_rewards_test_rewards_ledger_[a-z0-9_]{1,30}$/', $database) !== 1) {
    $fail('Refusing a database outside the isolated rewards-ledger namespace.');
}

if (! in_array($mode, [
    'evaluate', 'cap', 'reserve', 'debit', 'expire',
    'evaluate-fraud-race', 'recheck-fraud-race',
    'milestone', 'correction-debit', 'correction-reverse', 'credit',
    'refund', 'appeal-advance',
    'reserve-mismatch', 'debit-mismatch', 'refund-mismatch',
    'approve', 'overturn', 'fulfill', 'invalidate',
    'reverse', 'release', 'capture',
], true) || $readyDir === '' || ! in_array($slot, [0, 1], true)) {
    $fail('Missing race job arguments.');
}

$payloadFile = $readyDir . '/payload.json';

if (! is_file($payloadFile)) {
    $fail('Missing race payload.');
}

$payload = json_decode((string) file_get_contents($payloadFile), true);

if (! is_array($payload)) {
    $fail('Race payload must be JSON.');
}

$basePath = realpath(__DIR__ . '/../../../../');

if (! is_string($basePath) || ! is_file($basePath . '/vendor/autoload.php')) {
    $fail('Unable to locate the monorepo base path.');
}

require $basePath . '/vendor/autoload.php';

(new RewardRaceWorkerBoot('worker'))->bootForWorker();

$workerConfig = RewardLedgerWorkerDb::connectionConfig($database);

config(['database.connections.rewards_ledger_race' => $workerConfig]);
DB::purge('rewards_ledger_race');
DB::setDefaultConnection('rewards_ledger_race');

file_put_contents($readyDir . '/ready-' . $slot, (string) $slot);

$deadline = microtime(true) + 25.0;

while ((! is_file($readyDir . '/ready-0') || ! is_file($readyDir . '/ready-1')) && microtime(true) < $deadline) {
    usleep(20000);
}

if (! is_file($readyDir . '/ready-0') || ! is_file($readyDir . '/ready-1')) {
    $fail('Race barrier timed out.');
}

usleep(50000 * $slot);

$buildFact = static function (array $raw): RewardSourceFact {
    return new RewardSourceFact(
        sourceBusinessKey: (string) $raw['source_business_key'],
        outcome: (string) ($raw['outcome']),
        category: $raw['category'] ?? null,
        occurredAt: CarbonImmutable::parse((string) $raw['occurred_at']),
        verification: RewardVerificationLevel::from((string) $raw['verification']),
        isFirstTime: (bool) ($raw['is_first_time'] ?? true),
        actorId: $raw['actor_id'] ?? null,
        sharerId: $raw['sharer_id'] ?? null,
        actorRole: RewardBeneficiaryRole::from((string) ($raw['actor_role'] ?? 'participant')),
        isClaimedIdentity: (bool) ($raw['is_claimed_identity'] ?? true),
        isAttributed: (bool) ($raw['is_attributed'] ?? true),
        isAmbiguousDevice: (bool) ($raw['is_ambiguous_device'] ?? false),
        isBot: (bool) ($raw['is_bot'] ?? false),
        isCancelled: (bool) ($raw['is_cancelled'] ?? false),
        isValid: (bool) ($raw['is_valid'] ?? true),
        fraudStatus: RewardSourceFraudStatus::from((string) ($raw['fraud_status'] ?? 'clear')),
        correctionStatus: RewardSourceCorrectionStatus::from((string) ($raw['correction_status'] ?? 'current')),
        correctionId: $raw['correction_id'] ?? null,
    );
};

try {
    $scoped = static function (string $mode, array $payload): array {
        return isset($payload[$mode]) && is_array($payload[$mode]) ? $payload[$mode] : $payload;
    };

    $result = match ($mode) {
        'evaluate-fraud-race' => (function () use ($payload, $readyDir, $buildFact): array {
            $reader = new FakeRewardSourceFactReader;
            $reader->seed($buildFact((array) $payload['fact']));
            $observedWait = false;

            RewardAward::creating(function () use ($readyDir, &$observedWait): void {
                file_put_contents($readyDir . '/ready-award-insert', '1');
                $deadline = microtime(true) + 20;

                while (microtime(true) < $deadline) {
                    if (is_file($readyDir . '/ready-recheck-done')) {
                        return;
                    }

                    if (is_file($readyDir . '/ready-recheck-pid')) {
                        $pid = (int) file_get_contents($readyDir . '/ready-recheck-pid');
                        $waiting = DB::selectOne(
                            "select exists (select 1 from pg_locks where pid = ? and locktype = 'advisory' and not granted) as waiting",
                            [$pid],
                        );

                        if ((bool) $waiting->waiting) {
                            $observedWait = true;

                            return;
                        }
                    }

                    usleep(1000);
                }

                throw new RuntimeException('Correction did not reach the source lock or complete.');
            });

            $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
                (string) $payload['program_id'],
                RewardComponent::Points,
                'user',
                (string) $payload['recipient_id'],
                RewardBeneficiaryRole::Recipient,
                (string) $payload['source'],
                CarbonImmutable::parse((string) $payload['decision']),
            );

            return ['ok' => true, 'award_id' => (string) $result->award->getKey(), 'observed_wait' => $observedWait];
        })(),
        'recheck-fraud-race' => (function () use ($payload, $readyDir, $buildFact): array {
            $deadline = microtime(true) + 20;

            while (! is_file($readyDir . '/ready-award-insert')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Evaluation did not reach the award insert.');
                }

                usleep(1000);
            }

            $reader = new FakeRewardSourceFactReader;
            $reader->seed($buildFact(array_replace((array) $payload['fact'], ['fraud_status' => 'confirmed'])));
            file_put_contents($readyDir . '/ready-recheck-pid', (string) DB::selectOne('select pg_backend_pid() as pid')->pid);

            (new RecheckRewardSourceAction(app(RewardProgramLockApi::class), (string) $payload['source']))->handle(
                $reader,
                app(TransitionRewardAwardAction::class),
                app(InvalidateRewardMilestoneContributionAction::class),
            );
            file_put_contents($readyDir . '/ready-recheck-done', '1');

            return ['ok' => true];
        })(),
        'evaluate' => (function () use ($payload, $slot, $buildFact): array {
            $programs = array_values((array) $payload['program_ids']);
            $programId = (string) ($programs[$slot] ?? $programs[0]);

            $reader = new FakeRewardSourceFactReader;
            $reader->seed($buildFact((array) $payload['fact']));

            $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
                $programId,
                RewardComponent::from((string) $payload['component']),
                'user',
                (string) $payload['recipient_id'],
                RewardBeneficiaryRole::from((string) $payload['role']),
                (string) $payload['source'],
                CarbonImmutable::parse((string) $payload['decision']),
            );

            return [
                'ok' => true,
                'outcome' => $result->outcome->value,
                'duplicate' => $result->duplicate,
                'reasons' => $result->reasons,
                'award_id' => (string) $result->award->getKey(),
            ];
        })(),
        'cap' => (function () use ($payload, $slot, $buildFact): array {
            $sources = (array) $payload['sources'];
            $source = (string) $sources[$slot];

            $reader = new FakeRewardSourceFactReader;
            $fact = (array) $payload['fact'];
            $fact['source_business_key'] = $source;
            $reader->seed($buildFact($fact));

            $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
                (string) $payload['program_id'],
                RewardComponent::from((string) $payload['component']),
                'user',
                (string) $payload['recipient_id'],
                RewardBeneficiaryRole::from((string) $payload['role']),
                $source,
                CarbonImmutable::parse((string) $payload['decision']),
            );

            return [
                'ok' => true,
                'outcome' => $result->outcome->value,
                'award_id' => (string) $result->award->getKey(),
            ];
        })(),
        'reserve' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('reserve', $payload);
            $key = ($p['same_key'] ?? false) === true
                ? (string) $p['reservation_prefix']
                : (string) $p['reservation_prefix'] . '-slot-' . $slot;

            $movements = ReserveRewardPointsAction::run(
                'user',
                (string) $p['recipient_id'],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                $key,
                'race-reserve',
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'aggregate' => $movements[0]->aggregate_operation_key ?? null];
        })(),
        'debit' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('debit', $payload);
            $key = ($p['same_key'] ?? false) === true
                ? (string) $p['operation_prefix']
                : (string) $p['operation_prefix'] . '-slot-' . $slot;

            $movements = DebitRewardPointsAction::run(
                'user',
                (string) $p['recipient_id'],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                $key,
                'race-debit',
                null,
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'aggregate' => $movements[0]->aggregate_operation_key ?? null];
        })(),
        'expire' => (function () use ($payload, $scoped): array {
            $p = $scoped('expire', $payload);
            $movements = ExpireRewardPointsAction::run(
                'user',
                (string) $p['recipient_id'],
                (string) $p['family'],
                (string) $p['unit'],
                CarbonImmutable::parse((string) $p['as_of']),
            );

            return ['ok' => true, 'movements' => count($movements)];
        })(),
        'milestone' => (function () use ($payload, $slot, $buildFact): array {
            $sources = (array) $payload['sources'];
            $facts = (array) ($payload['facts'] ?? []);

            $reader = new FakeRewardSourceFactReader;

            foreach ($facts as $raw) {
                $reader->seed($buildFact((array) $raw));
            }

            $out = (new RecordRewardMilestoneContributionAction($reader, app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardGratitudePlanner::class)))->handle(
                'user',
                (string) $payload['recipient_id'],
                (string) $payload['family'],
                (string) $payload['milestone_key'],
                (int) $payload['target_count'],
                (int) $payload['window_days'],
                RewardComponent::from((string) $payload['component']),
                (array) $payload['reward'],
                (string) $sources[$slot],
                'user',
                (string) $payload['recipient_id'],
                RewardBeneficiaryRole::Recipient,
                (string) ($payload['outcome']),
                CarbonImmutable::parse((string) $payload['occurred_at']),
                (string) $payload['program_id'],
            );

            return [
                'ok' => true,
                'achieved' => $out['achieved'],
                'cycle_id' => (string) $out['cycle']->getKey(),
            ];
        })(),
        'correction-debit' => (function () use ($payload): array {
            $movements = DebitRewardPointsAction::run(
                'user',
                (string) $payload['recipient_id'],
                (string) $payload['family'],
                (string) $payload['unit'],
                (int) $payload['points'],
                (string) $payload['operation_key'],
                'race-spend',
                null,
                CarbonImmutable::parse((string) $payload['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements)];
        })(),
        'correction-reverse' => (function () use ($payload): array {
            $award = TransitionRewardAwardAction::run(
                (string) $payload['award_id'],
                RewardAwardStatus::Reversed,
                'user',
                (string) $payload['staff_id'],
                'staff',
                'race-correction',
                null,
                null,
                CarbonImmutable::parse((string) $payload['decided_at']),
            );

            return ['ok' => true, 'status' => $award->status->value];
        })(),
        'credit' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('credit', $payload);
            $key = isset($p['operation_prefix'])
                ? (string) $p['operation_prefix'] . '-slot-' . $slot
                : (string) $p['operation_key'];

            $movement = CreditRewardPointsAction::run(
                'user',
                (string) $p['recipient_id'],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                CarbonImmutable::parse((string) $p['available_at']),
                null,
                null,
                null,
                $key,
                'system',
                null,
                'race-credit',
                CarbonImmutable::parse((string) $p['available_at']),
            );

            return ['ok' => true, 'movement_id' => (string) $movement->getKey()];
        })(),
        'refund' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('refund', $payload);
            $key = ($p['same_key'] ?? false) === true
                ? (string) $p['refund_prefix']
                : (string) $p['refund_prefix'] . '-slot-' . $slot;

            $movements = RefundRewardPointsAction::run(
                $key,
                (string) $p['linked_aggregate'],
                (int) $p['points'],
                'race-refund',
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'aggregate' => $key];
        })(),
        'appeal-advance' => (function () use ($payload): array {
            $appeal = AdvanceRewardAppealAction::run(
                (string) $payload['appeal_id'],
                RewardAppealStatus::from((string) $payload['to']),
                'user',
                (string) $payload['reviewer_id'],
                'staff',
                'race-review',
                null,
                CarbonImmutable::parse((string) $payload['decided_at']),
            );

            return ['ok' => true, 'status' => $appeal->status->value, 'appeal_id' => (string) $appeal->getKey()];
        })(),
        'reserve-mismatch' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('reserve-mismatch', $payload);
            $recipients = array_values((array) $p['recipient_ids']);

            $movements = ReserveRewardPointsAction::run(
                'user',
                (string) $recipients[$slot],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                (string) $p['reservation_key'],
                'race-reserve',
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'recipient_id' => (string) $recipients[$slot]];
        })(),
        'debit-mismatch' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('debit-mismatch', $payload);
            $recipients = array_values((array) $p['recipient_ids']);

            $movements = DebitRewardPointsAction::run(
                'user',
                (string) $recipients[$slot],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                (string) $p['operation_key'],
                'race-debit',
                null,
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'recipient_id' => (string) $recipients[$slot]];
        })(),
        'refund-mismatch' => (function () use ($payload, $slot, $scoped): array {
            $p = $scoped('refund-mismatch', $payload);
            $linked = array_values((array) $p['linked_aggregates']);

            $movements = RefundRewardPointsAction::run(
                (string) $p['refund_key'],
                (string) $linked[$slot],
                (int) $p['points'],
                'race-refund',
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements), 'linked' => (string) $linked[$slot]];
        })(),
        'approve' => (function () use ($payload, $scoped, $buildFact): array {
            $p = $scoped('approve', $payload);

            $reader = new FakeRewardSourceFactReader;
            $reader->seed($buildFact((array) $p['fact']));

            $award = (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
                (string) $p['award_id'],
                RewardAwardStatus::Approved,
                'user',
                (string) $p['staff_id'],
                'staff',
                'race-approve',
                null,
                null,
                CarbonImmutable::parse((string) $p['decided_at']),
            );

            return ['ok' => true, 'status' => $award->status->value, 'award_id' => (string) $award->getKey()];
        })(),
        'overturn' => (function () use ($payload, $scoped, $buildFact): array {
            $p = $scoped('overturn', $payload);

            $reader = new FakeRewardSourceFactReader;
            $reader->seed($buildFact((array) $p['fact']));

            $evidence = isset($p['merit_override']) && is_array($p['merit_override'])
                ? ['merit_override' => array_values($p['merit_override'])]
                : null;

            $appeal = (new AdvanceRewardAppealAction(new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class))))->handle(
                (string) $p['appeal_id'],
                RewardAppealStatus::Overturned,
                'user',
                (string) $p['reviewer_id'],
                'admin',
                'race-overturn',
                $evidence,
                CarbonImmutable::parse((string) $p['decided_at']),
            );

            return ['ok' => true, 'status' => $appeal->status->value, 'appeal_id' => (string) $appeal->getKey()];
        })(),
        'fulfill' => (function () use ($payload, $scoped, $buildFact): array {
            $p = $scoped('fulfill', $payload);

            $reader = new FakeRewardSourceFactReader;

            foreach ((array) ($p['facts'] ?? [$p['fact']]) as $raw) {
                $reader->seed($buildFact((array) $raw));
            }

            $award = (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
                (string) $p['award_id'],
                RewardAwardStatus::Fulfilled,
                'user',
                (string) $p['staff_id'],
                'staff',
                'race-fulfill',
                null,
                null,
                CarbonImmutable::parse((string) $p['decided_at']),
            );

            return ['ok' => true, 'status' => $award->status->value, 'award_id' => (string) $award->getKey()];
        })(),
        'invalidate' => (function () use ($payload, $scoped): array {
            $p = $scoped('invalidate', $payload);

            $cycle = InvalidateRewardMilestoneContributionAction::run(
                (string) $p['contribution_id'],
                'user',
                (string) $p['staff_id'],
                'staff',
                'race-correction',
                CarbonImmutable::parse((string) $p['revoked_at']),
            );

            return ['ok' => true, 'status' => $cycle->status->value, 'count' => $cycle->current_count];
        })(),
        'reverse' => (function () use ($payload, $scoped): array {
            $p = $scoped('reverse', $payload);

            $resolver = new FakeRewardReservationResolver(array_values((array) ($p['voidable'] ?? [])));

            $award = (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), app(RewardSourceFactReader::class), $resolver, app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
                (string) $p['award_id'],
                RewardAwardStatus::Reversed,
                'user',
                (string) $p['staff_id'],
                'staff',
                'race-correction',
                null,
                null,
                CarbonImmutable::parse((string) $p['decided_at']),
            );

            return ['ok' => true, 'status' => $award->status->value, 'award_id' => (string) $award->getKey()];
        })(),
        'release' => (function () use ($payload, $scoped): array {
            $p = $scoped('release', $payload);

            $movements = ReleaseRewardPointsAction::run(
                (string) $p['reservation_key'],
                (string) ($p['reason'] ?? 'race-release'),
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements)];
        })(),
        'capture' => (function () use ($payload, $scoped): array {
            $p = $scoped('capture', $payload);

            $movements = DebitRewardPointsAction::run(
                'user',
                (string) $p['recipient_id'],
                (string) $p['family'],
                (string) $p['unit'],
                (int) $p['points'],
                (string) $p['operation_key'],
                (string) ($p['reason'] ?? 'race-capture'),
                (string) $p['reservation_key'],
                CarbonImmutable::parse((string) $p['occurred_at']),
            );

            return ['ok' => true, 'movements' => count($movements)];
        })(),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";

    exit(0);
} catch (Throwable $exception) {
    echo json_encode([
        'ok' => false,
        'error' => mb_substr($exception->getMessage(), 0, 300),
        'conflict' => str_contains($exception->getMessage(), 'cap_exceeded')
            || str_contains($exception->getMessage(), 'Insufficient available')
            || str_contains($exception->getMessage(), 'already used'),
    ], JSON_THROW_ON_ERROR) . "\n";

    exit(0);
}
