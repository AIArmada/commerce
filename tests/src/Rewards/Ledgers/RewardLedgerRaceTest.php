<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\AdvanceRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecordRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAdjustment;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppealDecision;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardCapCounter;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneCycle;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceComponentClaim;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceCoordinator;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Points\Actions\CreditRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\DebitRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\RefundRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ReserveRewardPointsAction;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Points\Models\RewardPointOperation;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Features\Programs\Actions\CreateRewardProgramAction;
use AIArmada\Rewards\Features\Programs\Actions\PublishRewardProgramVersionAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Features\Programs\Models\RewardProgramVersion;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerWorkerDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config()->set('rewards.owner.enabled', false);

    $config = RewardLedgerWorkerDb::connectionConfig();
    $socket = @fsockopen((string) $config['host'], (int) $config['port'], $errno, $errstr, 2);

    $this->assertNotFalse($socket, 'Isolated PostgreSQL fixture at 127.0.0.1:45432 is unavailable.');

    fclose($socket);
});

function ledgerRaceReadyDir(string $case): string
{
    $token = ParallelTesting::token();
    $dir = sys_get_temp_dir() . '/rewards-ledger-race-' . ($token !== false ? $token : 'serial') . '-' . $case . '-' . getmypid();

    if (! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    foreach (glob($dir . '/ready-*') ?: [] as $stale) {
        unlink($stale);
    }

    return $dir;
}

/**
 * @param  string|array{0: string, 1: string}  $modes
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function runLedgerRacePair(string $database, string | array $modes, array $payload, string $case): array
{
    $readyDir = ledgerRaceReadyDir($case);
    file_put_contents($readyDir . '/payload.json', json_encode($payload, JSON_THROW_ON_ERROR));

    $worker = __DIR__ . '/RewardLedgerRaceWorker.php';

    $make = fn (int $slot): Process => new Process([
        PHP_BINARY, $worker,

        '--database=' . $database,

        '--mode=' . (is_array($modes) ? $modes[$slot] : $modes),
        '--ready-dir=' . $readyDir,
        '--slot=' . $slot,
    ], timeout: 120);

    $first = $make(0);
    $second = $make(1);
    $first->start();
    $second->start();
    $first->wait();
    $second->wait();

    $decode = static function (Process $process): array {
        $exit = $process->getExitCode();
        $output = mb_trim($process->getOutput());

        if ($output === '') {
            return ['ok' => false, 'exit' => $exit, 'error' => mb_substr(mb_trim($process->getErrorOutput()), 0, 300)];
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($output, true);

        if (! is_array($decoded)) {
            return ['ok' => false, 'exit' => $exit, 'error' => 'Worker output was not JSON.'];
        }

        $decoded['exit'] = $exit;

        return $decoded;
    };

    return [$decode($first), $decode($second)];
}

/**
 * @param  array<string, mixed>  $a
 * @param  array<string, mixed>  $b
 */
function assertLedgerWorkersExited(array $a, array $b): void
{
    Assert::assertSame(0, $a['exit'] ?? null, 'Worker A failed: ' . ($a['error'] ?? json_encode($a)));
    Assert::assertSame(0, $b['exit'] ?? null, 'Worker B failed: ' . ($b['error'] ?? json_encode($b)));
}

/**
 * @return array<string, mixed>
 */
function raceFactPayload(string $source, string $recipientId): array
{
    return [
        'source_business_key' => $source,
        'outcome' => 'attendance',
        'category' => null,
        'occurred_at' => '2026-06-12T00:00:00Z',
        'verification' => 'staff_verified',
        'is_first_time' => true,
        'actor_id' => (string) Str::uuid(),
        'sharer_id' => $recipientId,
        'actor_role' => 'participant',
        'is_claimed_identity' => true,
        'is_attributed' => true,
        'is_ambiguous_device' => false,
        'is_bot' => false,
        'is_cancelled' => false,
        'is_valid' => true,
        'fraud_status' => 'clear',
        'correction_status' => 'current',
        'correction_id' => null,
    ];
}

/**
 * @return array{0: RewardProgram, 1: RewardProgramVersion, 2: string}
 */
function raceSeedProgram(string $family, string $case, ?array $caps = null, array $compatible = []): array
{
    $program = CreateRewardProgramAction::run($family . '-' . $case . '-' . Str::lower(Str::random(4)), 'Race program', RewardProgramMode::Points, null, null, 'race-test');

    $rules = RewardLedgerFixtures::rules();
    $rules['stacking'] = ['compatible_with' => $compatible];

    if ($caps !== null) {
        $rules['caps'] = $caps;
    }

    $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    $version = PublishRewardProgramVersionAction::run($program, $at, $rules, RewardLedgerFixtures::terms(), null, null, null, $at);

    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    $memberId = (string) Str::uuid();
    EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

    return [$program->refresh(), $version, $memberId];
}

it('keeps one canonical award under concurrent duplicate evaluations on isolated PostgreSQL', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('evaldup');

    try {
        [$program, , $memberId] = raceSeedProgram('race-evaldup', 'e1');

        $payload = [
            'program_ids' => [(string) $program->getKey()],
            'component' => 'points',
            'recipient_id' => $memberId,
            'role' => 'recipient',
            'source' => 'src-race-dup-1',
            'decision' => '2026-06-15T00:00:00Z',
            'fact' => raceFactPayload('src-race-dup-1', $memberId),
        ];

        [$a, $b] = runLedgerRacePair($database, 'evaluate', $payload, 'evaldup');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Evaldup worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Evaldup worker B failed: ' . ($b['error'] ?? json_encode($b)));

        $duplicates = array_filter([$a, $b], static fn (array $r): bool => ($r['duplicate'] ?? false) === true);

        expect($duplicates)->toHaveCount(1)
            ->and(RewardAward::query()->count())->toBe(1)
            ->and(RewardSourceComponentClaim::query()->count())->toBe(1)
            ->and(RewardSourceCoordinator::query()->count())->toBe(1)
            ->and(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Approved);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('freezes the first award when concurrent evaluations race a version switch', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('evalver');

    try {
        [$program, $v1, $memberId] = raceSeedProgram('race-evalver', 'e2');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-ver-1', $memberId));

        $first = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-ver-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        expect($first->award->amount_snapshot['points'])->toBe(10);

        $rules = RewardLedgerFixtures::rules();
        $rules['components'] = [['type' => 'points', 'points' => 50, 'unit' => 'pts']];
        $terms = RewardLedgerFixtures::terms();
        $terms['version_label'] = 'draft-2';
        $effective = CarbonImmutable::parse('2026-07-01T00:00:00Z');
        $v2 = PublishRewardProgramVersionAction::run($program, $effective, $rules, $terms, 'raise', null, null, $effective);
        EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $v2->getKey(), 'member-portal', CarbonImmutable::parse('2026-07-02T00:00:00Z'));

        $payload = [
            'program_ids' => [(string) $program->getKey()],
            'component' => 'points',
            'recipient_id' => $memberId,
            'role' => 'recipient',
            'source' => 'src-race-ver-1',
            'decision' => '2026-07-05T00:00:00Z',
            'fact' => raceFactPayload('src-race-ver-1', $memberId),
        ];

        [$a, $b] = runLedgerRacePair($database, 'evaluate', $payload, 'evalver');

        assertLedgerWorkersExited($a, $b);

        expect($a['duplicate'] ?? false)->toBeTrue()
            ->and($b['duplicate'] ?? false)->toBeTrue()
            ->and(RewardAward::query()->count())->toBe(1)
            ->and(RewardAward::query()->firstOrFail()->policy_snapshot['policy_version'])->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes two-family exclusivity races to a single claim', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('excl');

    try {
        [$programA, , $memberId] = raceSeedProgram('race-excla', 'x1');
        [$programB] = raceSeedProgram('race-exclb', 'x1');

        $versionB = $programB->versions()->orderBy('version')->firstOrFail();
        EnrollRewardMemberAction::run((string) $programB->getKey(), 'user', $memberId, (string) $versionB->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

        $payload = [
            'program_ids' => [(string) $programA->getKey(), (string) $programB->getKey()],
            'component' => 'points',
            'recipient_id' => $memberId,
            'role' => 'recipient',
            'source' => 'src-race-excl-1',
            'decision' => '2026-06-15T00:00:00Z',
            'fact' => raceFactPayload('src-race-excl-1', $memberId),
        ];

        [$a, $b] = runLedgerRacePair($database, 'evaluate', $payload, 'excl');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Excl worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Excl worker B failed: ' . ($b['error'] ?? json_encode($b)));

        $outcomes = [$a['outcome'] ?? null, $b['outcome'] ?? null];
        sort($outcomes);

        expect($outcomes)->toBe(['awarded', 'rejected'])
            ->and(RewardSourceComponentClaim::query()->count())->toBe(1)
            ->and(RewardAward::query()->count())->toBe(2);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('stacks compatible families concurrently without losing either award', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('compat');

    try {
        $programA = CreateRewardProgramAction::run('race-compa-c1-' . 'pgsql', 'Race program', RewardProgramMode::Points, null, null, 'race-test');
        $programB = CreateRewardProgramAction::run('race-compb-c1-' . 'pgsql', 'Race program', RewardProgramMode::Points, null, null, 'race-test');

        $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');

        foreach ([$programA, $programB] as $program) {
            $other = $program->is($programA) ? $programB->family_key : $programA->family_key;
            $rules = RewardLedgerFixtures::rules();
            $rules['stacking'] = ['compatible_with' => [$other]];
            $rules['caps'] = [['scope' => 'recipient_program_day', 'limit' => 10]];
            $version = PublishRewardProgramVersionAction::run($program, $at, $rules, RewardLedgerFixtures::terms(), null, null, null, $at);
            TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
            TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);
        }

        $memberId = (string) Str::uuid();

        foreach ([$programA, $programB] as $program) {
            $version = $program->versions()->orderBy('version')->firstOrFail();
            EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));
        }

        $payload = [
            'program_ids' => [(string) $programA->getKey(), (string) $programB->getKey()],
            'component' => 'points',
            'recipient_id' => $memberId,
            'role' => 'recipient',
            'source' => 'src-race-comp-1',
            'decision' => '2026-06-15T00:00:00Z',
            'fact' => raceFactPayload('src-race-comp-1', $memberId),
        ];

        [$a, $b] = runLedgerRacePair($database, 'evaluate', $payload, 'compat');

        assertLedgerWorkersExited($a, $b);

        Assert::assertSame('awarded', $a['outcome'] ?? null, 'Compat worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertSame('awarded', $b['outcome'] ?? null, 'Compat worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->count())->toBe(2)
            ->and(RewardSourceComponentClaim::query()->count())->toBe(2);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('never overspends a cap under concurrent evaluations', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('caprace');

    try {
        [$program, , $memberId] = raceSeedProgram('race-cap', 'c1', [
            ['scope' => 'recipient_source_component', 'limit' => 1],
            ['scope' => 'program_total', 'limit' => 1],
        ]);

        $fact = raceFactPayload('src-race-cap-a', $memberId);

        $payload = [
            'program_id' => (string) $program->getKey(),
            'component' => 'points',
            'recipient_id' => $memberId,
            'role' => 'recipient',
            'sources' => ['src-race-cap-a', 'src-race-cap-b'],
            'decision' => '2026-06-15T00:00:00Z',
            'fact' => $fact,
        ];

        [$a, $b] = runLedgerRacePair($database, 'cap', $payload, 'caprace');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1)
            ->and(RewardAward::query()->count())->toBe(1);

        $loser = ($a['ok'] ?? false) === true ? $b : $a;

        expect($loser['conflict'] ?? false)->toBeTrue()
            ->and(RewardCapCounter::query()->where('scope', 'program_total')->firstOrFail()->consumed)->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes simultaneous point reserves without overspending', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('rsvrace');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rsv-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rsv-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

        $payload = [
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'points' => 60,
            'reservation_prefix' => 'rsv:race-1',
            'occurred_at' => '2026-06-05T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'reserve', $payload, 'rsvrace');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($buckets->reserved)->toBe(60)
            ->and($buckets->available)->toBe(40);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes simultaneous point debits without going negative', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('debrace');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-deb-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-deb-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

        $payload = [
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'points' => 60,
            'operation_prefix' => 'spend:race-1',
            'occurred_at' => '2026-06-05T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'debit', $payload, 'debrace');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($buckets->spent)->toBe(60)
            ->and($buckets->available)->toBe(40);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('expires a lot exactly once under concurrent expiry runs', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('exprace');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-exp-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-01T00:00:00Z'), null, null, 'op:race-exp-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

        $payload = [
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'as_of' => '2026-07-02T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'expire', $payload, 'exprace');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Expire worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Expire worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardPointMovement::query()->where('kind', 'expire')->count())->toBe(1);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-07-03T00:00:00Z'));

        expect($buckets->expired)->toBe(50)
            ->and($buckets->available)->toBe(0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('achieves a milestone exactly once under concurrent contributions', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('milerace');

    try {
        $program = CreateRewardProgramAction::run('race-mile-m1-' . Str::lower(Str::random(4)), 'Race program', RewardProgramMode::Points, null, null, 'race-test');
        $rules = RewardLedgerFixtures::rules();
        $rules['milestones'] = [['key' => 'race-two', 'target_count' => 2, 'window_days' => 30, 'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts']]];
        $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
        $version = PublishRewardProgramVersionAction::run($program, $at, $rules, RewardLedgerFixtures::terms(), null, null, null, $at);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);
        $recipient = (string) Str::uuid();
        EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $recipient, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));
        $program = $program->refresh();

        $factA = raceFactPayload('src-race-mile-a', $recipient);
        $factA['occurred_at'] = '2026-06-10T00:00:00Z';
        $factB = raceFactPayload('src-race-mile-b', $recipient);
        $factB['occurred_at'] = '2026-06-10T00:00:00Z';

        $payload = [
            'recipient_id' => $recipient,
            'family' => $program->family_key,
            'milestone_key' => 'race-two',
            'target_count' => 2,
            'window_days' => 30,
            'component' => 'points',
            'reward' => ['points' => 25, 'unit' => 'pts'],
            'sources' => ['src-race-mile-a', 'src-race-mile-b'],
            'facts' => [$factA, $factB],
            'outcome' => 'attendance',
            'occurred_at' => '2026-06-10T00:00:00Z',
            'program_id' => (string) $program->getKey(),
        ];

        [$a, $b] = runLedgerRacePair($database, 'milestone', $payload, 'milerace');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Milestone worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Milestone worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->count())->toBe(1)
            ->and(RewardMilestoneCycle::query()->firstOrFail()->current_count)->toBe(2);

        $achieved = array_filter([$a, $b], static fn (array $r): bool => ($r['achieved'] ?? false) === true);

        expect($achieved)->toHaveCount(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps buckets coherent when correction races spending', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('corrrace');

    try {
        [$program, , $memberId] = raceSeedProgram('race-corr', 'r1');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-corr-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-corr-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle($result->award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

        expect(RewardPointLot::query()->count())->toBe(1);

        $payload = [
            'recipient_id' => $memberId,
            'family' => $program->family_key,
            'unit' => 'pts',
            'points' => 10,
            'operation_key' => 'spend:race-corr-1',
            'occurred_at' => '2026-06-17T00:00:00Z',
            'award_id' => (string) $result->award->getKey(),
            'staff_id' => $staff,
            'decided_at' => '2026-06-17T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, ['correction-debit', 'correction-reverse'], $payload, 'corrrace');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($b['ok'] ?? false, 'Correction worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Reversed);

        $buckets = RewardPointLedger::balancesFor('user', $memberId, $program->family_key, 'pts', CarbonImmutable::parse('2026-06-18T00:00:00Z'));

        expect($buckets->available)->toBe(0)
            ->and($buckets->spent + $buckets->reserved + $buckets->expired)->toBeLessThanOrEqual(10);

        $debits = (int) RewardPointMovement::query()->where('kind', 'debit')->sum('delta');
        $clawbacks = (int) RewardPointMovement::query()->where('kind', 'adjust')->where('delta', '<', 0)->sum('delta');

        expect($debits - $clawbacks)->toBe(10);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('collapses concurrent same-key credits onto one lot', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('creditreplay');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-crep-' . 'pgsql';

        $payload = [
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'points' => 40,
            'available_at' => '2026-06-01T00:00:00Z',
            'operation_key' => 'op:race-same-credit',
        ];

        [$a, $b] = runLedgerRacePair($database, 'credit', $payload, 'creditreplay');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Credit replay worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Credit replay worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(($a['movement_id'] ?? null))->toBe($b['movement_id'] ?? null)
            ->and(RewardPointLot::query()->count())->toBe(1)
            ->and(RewardPointMovement::query()->count())->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('collapses concurrent same-key reserves onto one reservation', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('rsvreplay');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rrp-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rrp-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

        $payload = [
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'points' => 60,
            'reservation_prefix' => 'rsv:race-same-1',
            'same_key' => true,
            'occurred_at' => '2026-06-05T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'reserve', $payload, 'rsvreplay');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Reserve replay worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Reserve replay worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(($a['aggregate'] ?? null))->toBe($b['aggregate'] ?? null);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($buckets->reserved)->toBe(60)
            ->and($buckets->available)->toBe(40);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('leaves no partial movements when point operations fail on isolated PostgreSQL', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('atomic');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-atomic-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-atomic-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

        expect(fn () => ReserveRewardPointsAction::run('user', $recipient, $family, 'pts', 31, 'rsv:race-atomic-1', 'over', CarbonImmutable::parse('2026-06-05T00:00:00Z')))
            ->toThrow(InvalidArgumentException::class, 'Insufficient available');

        expect(fn () => DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 31, 'spend:race-atomic-1', 'over', null, CarbonImmutable::parse('2026-06-05T00:00:00Z')))
            ->toThrow(InvalidArgumentException::class, 'Insufficient available');

        expect(RewardPointMovement::query()->count())->toBe(1);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($buckets->available)->toBe(30)
            ->and($buckets->total())->toBe(30);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('collapses concurrent same-key refunds onto one allocation', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refundreplay');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rref-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rref-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 20, 'spend:race-rref-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        $payload = [
            'linked_aggregate' => 'spend:race-rref-1',
            'points' => 12,
            'refund_prefix' => 'refund:race-same-1',
            'same_key' => true,
            'occurred_at' => '2026-06-06T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'refund', $payload, 'refundreplay');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Refund replay worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Refund replay worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(($a['aggregate'] ?? null))->toBe($b['aggregate'] ?? null)
            ->and(RewardPointLot::query()->count())->toBe(2)
            ->and(RewardPointMovement::query()->where('kind', 'refund')->count())->toBe(1);

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'));

        expect($buckets->available)->toBe(42)
            ->and($buckets->spent)->toBe(20);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('bounds concurrent distinct partial refunds by the debited total', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refundcap');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rfc-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rfc-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 20, 'spend:race-rfc-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        $payload = [
            'linked_aggregate' => 'spend:race-rfc-1',
            'points' => 15,
            'refund_prefix' => 'refund:race-cap-1',
            'same_key' => false,
            'occurred_at' => '2026-06-06T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'refund', $payload, 'refundcap');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $refunded = (int) RewardPointMovement::query()->where('kind', 'refund')->sum('delta');

        expect($refunded)->toBe(15);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes concurrent appeal advances without duplicate decisions', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('appealrace');

    try {
        [$program, , $memberId] = raceSeedProgram('race-appeal', 'a1');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-appeal-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-appeal-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $opened = OpenRewardAppealAction::run($result->award, 'user', $memberId, 'member', 'please-recheck', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'));
        $reviewer = RewardLedgerFixtures::staffId();

        $payload = [
            'appeal_id' => (string) $opened->getKey(),
            'to' => 'in_review',
            'reviewer_id' => $reviewer,
            'decided_at' => '2026-06-21T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'appeal-advance', $payload, 'appealrace');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Appeal worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Appeal worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAppeal::query()->whereKey($opened->getKey())->firstOrFail()->status->value)->toBe('in_review')
            ->and(RewardAppealDecision::query()->where('appeal_id', $opened->getKey())->count())->toBe(2);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('refuses concurrent mismatched reservation reuse across disjoint recipients', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('rsvmismatch');

    try {
        $first = (string) Str::uuid();
        $second = (string) Str::uuid();
        $family = 'race-rmm-' . 'pgsql';

        foreach ([$first, $second] as $index => $recipient) {
            CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-10T00:00:00Z'), null, null, 'op:race-rmm-credit-' . $index . 'a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
            CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-09-10T00:00:00Z'), null, null, 'op:race-rmm-credit-' . $index . 'b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        }

        $payload = [
            'recipient_ids' => [$first, $second],
            'family' => $family,
            'unit' => 'pts',
            'points' => 50,
            'reservation_key' => 'rsv:race-mismatch-1',
            'occurred_at' => '2026-06-05T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'reserve-mismatch', $payload, 'rsvmismatch');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $winner = ($a['ok'] ?? false) === true ? $a : $b;
        $loser = ($a['ok'] ?? false) === true ? $b : $a;

        expect($loser['error'] ?? '')->toContain('different recipient');

        $operation = RewardPointOperation::query()->where('kind', 'reserve')->where('operation_key', 'rsv:race-mismatch-1')->firstOrFail();

        expect(RewardPointOperation::query()->where('kind', 'reserve')->count())->toBe(1)
            ->and((string) $operation->recipient_id)->toBe($winner['recipient_id'] ?? null);

        $winnerId = (string) $winner['recipient_id'];
        $loserId = $winnerId === $first ? $second : $first;

        $winnerBuckets = RewardPointLedger::balancesFor('user', $winnerId, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));
        $loserBuckets = RewardPointLedger::balancesFor('user', $loserId, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($winnerBuckets->reserved)->toBe(50)
            ->and($winnerBuckets->available)->toBe(30)
            ->and($loserBuckets->reserved)->toBe(0)
            ->and($loserBuckets->available)->toBe(80);

        $loserLotIds = RewardPointLot::query()->where('recipient_id', $loserId)->pluck('id')->all();

        expect(RewardPointMovement::query()->whereIn('lot_id', $loserLotIds)->where('kind', 'reserve')->count())->toBe(0);

        $recovery = ReserveRewardPointsAction::run('user', $loserId, $family, 'pts', 50, 'rsv:race-mismatch-retry', 'hold', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($recovery)->not->toBe([])
            ->and(RewardPointLedger::balancesFor('user', $loserId, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'))->reserved)->toBe(50);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('refuses concurrent mismatched debit reuse across disjoint recipients', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('debmismatch');

    try {
        $first = (string) Str::uuid();
        $second = (string) Str::uuid();
        $family = 'race-dmm-' . 'pgsql';

        foreach ([$first, $second] as $index => $recipient) {
            CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-10T00:00:00Z'), null, null, 'op:race-dmm-credit-' . $index . 'a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
            CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-09-10T00:00:00Z'), null, null, 'op:race-dmm-credit-' . $index . 'b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        }

        $payload = [
            'recipient_ids' => [$first, $second],
            'family' => $family,
            'unit' => 'pts',
            'points' => 50,
            'operation_key' => 'spend:race-mismatch-1',
            'occurred_at' => '2026-06-05T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'debit-mismatch', $payload, 'debmismatch');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $winner = ($a['ok'] ?? false) === true ? $a : $b;
        $loser = ($a['ok'] ?? false) === true ? $b : $a;

        expect($loser['error'] ?? '')->toContain('different recipient');

        $operation = RewardPointOperation::query()->where('kind', 'debit')->where('operation_key', 'spend:race-mismatch-1')->firstOrFail();

        expect(RewardPointOperation::query()->where('kind', 'debit')->count())->toBe(1)
            ->and((string) $operation->recipient_id)->toBe($winner['recipient_id'] ?? null);

        $winnerId = (string) $winner['recipient_id'];
        $loserId = $winnerId === $first ? $second : $first;

        $winnerBuckets = RewardPointLedger::balancesFor('user', $winnerId, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));
        $loserBuckets = RewardPointLedger::balancesFor('user', $loserId, $family, 'pts', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($winnerBuckets->spent)->toBe(50)
            ->and($winnerBuckets->available)->toBe(30)
            ->and($loserBuckets->spent)->toBe(0)
            ->and($loserBuckets->available)->toBe(80);

        $loserLotIds = RewardPointLot::query()->where('recipient_id', $loserId)->pluck('id')->all();

        expect(RewardPointMovement::query()->whereIn('lot_id', $loserLotIds)->where('kind', 'debit')->count())->toBe(0);

        $recovery = DebitRewardPointsAction::run('user', $loserId, $family, 'pts', 50, 'spend:race-mismatch-retry', 'spend', null, CarbonImmutable::parse('2026-06-06T00:00:00Z'));

        expect($recovery)->not->toBe([])
            ->and(RewardPointLedger::balancesFor('user', $loserId, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'))->spent)->toBe(50);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('refuses concurrent refund reuse across different linked debits', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refmismatch');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-fmm-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-fmm-credit-a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-fmm-credit-b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 20, 'spend:race-fmm-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 20, 'spend:race-fmm-2', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        $payload = [
            'linked_aggregates' => ['spend:race-fmm-1', 'spend:race-fmm-2'],
            'points' => 10,
            'refund_key' => 'refund:race-mismatch-1',
            'occurred_at' => '2026-06-06T00:00:00Z',
        ];

        [$a, $b] = runLedgerRacePair($database, 'refund-mismatch', $payload, 'refmismatch');

        assertLedgerWorkersExited($a, $b);

        $wins = array_filter([$a, $b], static fn (array $r): bool => ($r['ok'] ?? false) === true);

        expect($wins)->toHaveCount(1);

        $winner = ($a['ok'] ?? false) === true ? $a : $b;
        $loser = ($a['ok'] ?? false) === true ? $b : $a;

        expect($loser['error'] ?? '')->toContain('different debit aggregate');

        $operation = RewardPointOperation::query()->where('kind', 'refund')->where('operation_key', 'refund:race-mismatch-1')->firstOrFail();

        expect(RewardPointOperation::query()->where('kind', 'refund')->count())->toBe(1)
            ->and((string) $operation->linked_aggregate_key)->toBe($winner['linked'] ?? null)
            ->and((int) RewardPointMovement::query()->where('kind', 'refund')->sum('delta'))->toBe(10);

        $loserLinked = ($winner['linked'] ?? null) === 'spend:race-fmm-1' ? 'spend:race-fmm-2' : 'spend:race-fmm-1';

        $recovery = RefundRewardPointsAction::run('refund:race-mismatch-retry', $loserLinked, 10, 'retry', CarbonImmutable::parse('2026-06-07T00:00:00Z'));

        expect($recovery)->not->toBe([])
            ->and((int) RewardPointMovement::query()->where('kind', 'refund')->sum('delta'))->toBe(20);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes concurrent double approvals without duplicate obligations', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('approve2');

    try {
        [$program, , $memberId] = raceSeedProgram('race-approve2', 'p1');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-approve2-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-approve2-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        $payload = [
            'award_id' => (string) $result->award->getKey(),
            'staff_id' => $staff,
            'decided_at' => '2026-06-17T00:00:00Z',
            'fact' => raceFactPayload('src-race-approve2-1', $memberId),
        ];

        [$a, $b] = runLedgerRacePair($database, 'approve', $payload, 'approve2');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Approve worker A failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Approve worker B failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Approved)
            ->and(RewardAward::query()->firstOrFail()->entries()->count())->toBe(2)
            ->and(RewardSourceComponentClaim::query()->count())->toBe(1)
            ->and(RewardCapCounter::query()->where('scope', 'recipient_source_component')->firstOrFail()->consumed)->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps direct approval and appeal overturn coherent under contention', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('approveover');

    try {
        [$program, , $memberId] = raceSeedProgram('race-approveover', 'p2');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-ao-held', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));
        $reader->seed(RewardLedgerFixtures::fact('src-race-ao-rej', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['verification' => RewardVerificationLevel::Unverified]));

        $held = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-ao-held',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );
        $rejected = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-ao-rej',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $opened = OpenRewardAppealAction::run($rejected->award, 'user', $memberId, 'member', 'please', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'));
        $reviewer = RewardLedgerFixtures::staffId();

        AdvanceRewardAppealAction::run($opened, RewardAppealStatus::InReview, 'user', $reviewer, 'admin', 'taking', null, CarbonImmutable::parse('2026-06-21T00:00:00Z'));

        $staff = RewardLedgerFixtures::staffId();

        [$a, $b] = runLedgerRacePair($database, ['approve', 'overturn'], [
            'approve' => [
                'award_id' => (string) $held->award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-22T00:00:00Z',
                'fact' => raceFactPayload('src-race-ao-held', $memberId),
            ],
            'overturn' => [
                'appeal_id' => (string) $opened->getKey(),
                'reviewer_id' => $reviewer,
                'decided_at' => '2026-06-22T00:00:00Z',
                'fact' => raceFactPayload('src-race-ao-rej', $memberId),
            ],
        ], 'approveover');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Approve worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Overturn worker failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->whereKey($held->award->getKey())->firstOrFail()->status)->toBe(RewardAwardStatus::Approved)
            ->and(RewardAward::query()->whereKey($rejected->award->getKey())->firstOrFail()->status)->toBe(RewardAwardStatus::Approved)
            ->and(RewardSourceComponentClaim::query()->count())->toBe(2)
            ->and(RewardAward::query()->whereKey($rejected->award->getKey())->firstOrFail()->entries()->count())->toBe(2);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps milestone fulfillment coherent when a correction races it', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('milefulfill');

    try {
        $program = CreateRewardProgramAction::run('race-milef-m1-' . Str::lower(Str::random(4)), 'Race program', RewardProgramMode::Points, null, null, 'race-test');
        $rules = RewardLedgerFixtures::rules();
        $rules['milestones'] = [['key' => 'race-fulfill-two', 'target_count' => 2, 'window_days' => 30, 'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts']]];
        $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
        $version = PublishRewardProgramVersionAction::run($program, $at, $rules, RewardLedgerFixtures::terms(), null, null, null, $at);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);
        $recipient = (string) Str::uuid();
        EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $recipient, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));
        $program = $program->refresh();

        $reader = new FakeRewardSourceFactReader;
        $sources = ['src-race-milef-a', 'src-race-milef-b', 'src-race-milef-c'];

        foreach ($sources as $source) {
            $reader->seed(RewardLedgerFixtures::fact($source, $recipient, '2026-06-10T00:00:00Z'));

            (new RecordRewardMilestoneContributionAction($reader, app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardGratitudePlanner::class)))->handle(
                'user',
                $recipient,
                $program->family_key,
                'race-fulfill-two',
                2,
                30,
                RewardComponent::Points,
                ['points' => 25, 'unit' => 'pts'],
                $source,
                'user',
                $recipient,
                RewardBeneficiaryRole::Recipient,
                'attendance',
                CarbonImmutable::parse('2026-06-10T00:00:00Z'),
                (string) $program->getKey(),
            );
        }

        $cycle = RewardMilestoneCycle::query()->firstOrFail();
        $award = RewardAward::query()->whereKey($cycle->award_id)->firstOrFail();
        $staff = RewardLedgerFixtures::staffId();
        $revoke = RewardMilestoneContribution::query()->where('source_business_key', 'src-race-milef-a')->firstOrFail();

        $facts = [];

        foreach ($sources as $source) {
            $fact = raceFactPayload($source, $recipient);
            $fact['occurred_at'] = '2026-06-10T00:00:00Z';
            $facts[] = $fact;
        }

        [$a, $b] = runLedgerRacePair($database, ['fulfill', 'invalidate'], [
            'fulfill' => [
                'award_id' => (string) $award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-18T00:00:00Z',
                'facts' => $facts,
            ],
            'invalidate' => [
                'contribution_id' => (string) $revoke->getKey(),
                'staff_id' => $staff,
                'revoked_at' => '2026-06-18T00:00:00Z',
            ],
        ], 'milefulfill');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Fulfill worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Invalidate worker failed: ' . ($b['error'] ?? json_encode($b)));

        expect($award->refresh()->status)->toBe(RewardAwardStatus::Fulfilled)
            ->and($cycle->refresh()->current_count)->toBe(2)
            ->and($cycle->status->value)->toBe('achieved')
            ->and(RewardPointLot::query()->where('award_id', $award->getKey())->count())->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps refund and credit coherent under sequence contention', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refundcredit');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rfc2-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-10T00:00:00Z'), null, null, 'op:race-rfc2-a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-09-10T00:00:00Z'), null, null, 'op:race-rfc2-b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rfc2-c', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 50, 'spend:race-rfc2-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['refund', 'credit'], [
            'refund' => [
                'linked_aggregate' => 'spend:race-rfc2-1',
                'points' => 20,
                'refund_prefix' => 'refund:race-c2-1',
                'same_key' => true,
                'occurred_at' => '2026-06-06T00:00:00Z',
            ],
            'credit' => [
                'recipient_id' => $recipient,
                'family' => $family,
                'unit' => 'pts',
                'points' => 30,
                'available_at' => '2026-06-06T00:00:00Z',
                'operation_prefix' => 'op:race-c2-credit',
            ],
        ], 'refundcredit');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Refund worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Credit worker failed: ' . ($b['error'] ?? json_encode($b)));

        $seqs = RewardPointLot::query()->pluck('seq')->all();

        expect($seqs)->toHaveCount(count(array_unique($seqs)));

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'));

        expect($buckets->total())->toBe(170)
            ->and($buckets->spent)->toBe(50);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps refund and debit coherent under cross-path contention', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refunddebit');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rfd-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-10T00:00:00Z'), null, null, 'op:race-rfd-a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-09-10T00:00:00Z'), null, null, 'op:race-rfd-b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rfd-c', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 50, 'spend:race-rfd-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['refund', 'debit'], [
            'refund' => [
                'linked_aggregate' => 'spend:race-rfd-1',
                'points' => 20,
                'refund_prefix' => 'refund:race-c3-1',
                'same_key' => true,
                'occurred_at' => '2026-06-06T00:00:00Z',
            ],
            'debit' => [
                'recipient_id' => $recipient,
                'family' => $family,
                'unit' => 'pts',
                'points' => 30,
                'operation_prefix' => 'spend:race-c3-2',
                'occurred_at' => '2026-06-06T00:00:00Z',
            ],
        ], 'refunddebit');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Refund worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Debit worker failed: ' . ($b['error'] ?? json_encode($b)));

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'));

        expect($buckets->total())->toBe(140)
            ->and($buckets->spent)->toBe(80)
            ->and($buckets->available)->toBe(60);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps refund and expiry coherent under cross-path contention', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refundexp');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rfx-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-01T00:00:00Z'), null, null, 'op:race-rfx-a', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-01T00:00:00Z'), null, null, 'op:race-rfx-b', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 40, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rfx-c', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 50, 'spend:race-rfx-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['refund', 'expire'], [
            'refund' => [
                'linked_aggregate' => 'spend:race-rfx-1',
                'points' => 20,
                'refund_prefix' => 'refund:race-c4-1',
                'same_key' => true,
                'occurred_at' => '2026-07-02T00:00:00Z',
            ],
            'expire' => [
                'recipient_id' => $recipient,
                'family' => $family,
                'unit' => 'pts',
                'as_of' => '2026-07-02T00:00:00Z',
            ],
        ], 'refundexp');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Refund worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Expire worker failed: ' . ($b['error'] ?? json_encode($b)));

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-07-03T00:00:00Z'));

        expect($buckets->total())->toBe(140)
            ->and($buckets->spent)->toBe(50)
            ->and($buckets->expired)->toBe(50)
            ->and($buckets->available)->toBe(40);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('keeps refund and reserve coherent under cross-path contention', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('refundrsv');

    try {
        $recipient = (string) Str::uuid();
        $family = 'race-rrf-' . 'pgsql';

        CreditRewardPointsAction::run('user', $recipient, $family, 'pts', 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:race-rrf-credit', 'system', null, 'race-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        DebitRewardPointsAction::run('user', $recipient, $family, 'pts', 20, 'spend:race-rrf-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['refund', 'reserve'], [
            'linked_aggregate' => 'spend:race-rrf-1',
            'points' => 10,
            'refund_prefix' => 'refund:race-x-1',
            'same_key' => true,
            'occurred_at' => '2026-06-06T00:00:00Z',
            'recipient_id' => $recipient,
            'family' => $family,
            'unit' => 'pts',
            'reservation_prefix' => 'rsv:race-x-1',
        ], 'refundrsv');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Refund worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Reserve worker failed: ' . ($b['error'] ?? json_encode($b)));

        $buckets = RewardPointLedger::balancesFor('user', $recipient, $family, 'pts', CarbonImmutable::parse('2026-06-07T00:00:00Z'));
        $total = $buckets->available + $buckets->reserved + $buckets->spent + $buckets->expired + $buckets->pending;

        expect($total)->toBe(110)
            ->and($buckets->spent)->toBe(20)
            ->and($buckets->reserved)->toBe(10);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('converges attested reversal and release with no resurrection', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('corrrevrel');

    try {
        [$program, , $memberId] = raceSeedProgram('race-crevrel', 'r1');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-crevrel-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-crevrel-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle($result->award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

        ReserveRewardPointsAction::run('user', $memberId, $program->family_key, 'pts', 10, 'rsv:race-crevrel-1', 'hold', CarbonImmutable::parse('2026-06-16T12:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['reverse', 'release'], [
            'reverse' => [
                'award_id' => (string) $result->award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-17T00:00:00Z',
                'voidable' => ['rsv:race-crevrel-1'],
            ],
            'release' => [
                'reservation_key' => 'rsv:race-crevrel-1',
                'reason' => 'race-release',
                'occurred_at' => '2026-06-17T00:00:00Z',
            ],
        ], 'corrrevrel');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Reverse worker failed: ' . ($a['error'] ?? json_encode($a)));
        Assert::assertTrue($b['ok'] ?? false, 'Release worker failed: ' . ($b['error'] ?? json_encode($b)));

        expect(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Reversed)
            ->and(RewardAdjustment::query()->count())->toBe(0)
            ->and(RewardPointMovement::query()->where('kind', 'reserve')->count())->toBe(1)
            ->and(RewardPointMovement::query()->where('kind', 'release')->count())->toBe(1)
            ->and((int) RewardPointMovement::query()->where('kind', 'adjust')->sum('delta'))->toBe(-10);

        $buckets = RewardPointLedger::balancesFor('user', $memberId, $program->family_key, 'pts', CarbonImmutable::parse('2026-06-18T00:00:00Z'));

        expect($buckets->available)->toBe(0)
            ->and($buckets->reserved)->toBe(0)
            ->and($buckets->spent)->toBe(0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('blocks unattested reversal under release contention, then converges', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('corrrevun');

    try {
        [$program, , $memberId] = raceSeedProgram('race-crevun', 'r2');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-crevun-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-crevun-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle($result->award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

        ReserveRewardPointsAction::run('user', $memberId, $program->family_key, 'pts', 10, 'rsv:race-crevun-1', 'hold', CarbonImmutable::parse('2026-06-16T12:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['reverse', 'release'], [
            'reverse' => [
                'award_id' => (string) $result->award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-17T00:00:00Z',
                'voidable' => [],
            ],
            'release' => [
                'reservation_key' => 'rsv:race-crevun-1',
                'reason' => 'race-release',
                'occurred_at' => '2026-06-17T00:00:00Z',
            ],
        ], 'corrrevun');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($b['ok'] ?? false, 'Release worker failed: ' . ($b['error'] ?? json_encode($b)));

        if (($a['ok'] ?? false) !== true) {
            expect($a['error'] ?? '')->toContain('unknown external status');
        }

        $reversed = TransitionRewardAwardAction::run($result->award, RewardAwardStatus::Reversed, 'user', $staff, 'staff', 'race-retry', null, null, CarbonImmutable::parse('2026-06-17T12:00:00Z'));

        expect($reversed->status)->toBe(RewardAwardStatus::Reversed)
            ->and(RewardAdjustment::query()->count())->toBe(0)
            ->and(RewardPointMovement::query()->where('kind', 'release')->count())->toBe(1)
            ->and((int) RewardPointMovement::query()->where('kind', 'adjust')->sum('delta'))->toBe(-10);

        $buckets = RewardPointLedger::balancesFor('user', $memberId, $program->family_key, 'pts', CarbonImmutable::parse('2026-06-18T00:00:00Z'));

        expect($buckets->available)->toBe(0)
            ->and($buckets->reserved)->toBe(0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes reversal and capture to exactly one settlement', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('corrrevcap');

    try {
        [$program, , $memberId] = raceSeedProgram('race-crevcap', 'r3');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-crevcap-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-crevcap-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle($result->award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

        ReserveRewardPointsAction::run('user', $memberId, $program->family_key, 'pts', 10, 'rsv:race-crevcap-1', 'hold', CarbonImmutable::parse('2026-06-16T12:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['reverse', 'capture'], [
            'reverse' => [
                'award_id' => (string) $result->award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-17T00:00:00Z',
                'voidable' => ['rsv:race-crevcap-1'],
            ],
            'capture' => [
                'recipient_id' => $memberId,
                'family' => $program->family_key,
                'unit' => 'pts',
                'points' => 10,
                'operation_key' => 'spend:race-crevcap-1',
                'reservation_key' => 'rsv:race-crevcap-1',
                'occurred_at' => '2026-06-17T00:00:00Z',
            ],
        ], 'corrrevcap');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Reverse worker failed: ' . ($a['error'] ?? json_encode($a)));

        expect(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Reversed);

        if (($b['ok'] ?? false) === true) {
            $dispute = RewardAdjustment::query()->firstOrFail();

            expect($dispute->amount_snapshot['consumed_points'])->toBe(10)
                ->and((int) RewardPointMovement::query()->where('kind', 'debit')->sum('delta'))->toBe(10)
                ->and(RewardPointMovement::query()->where('kind', 'release')->count())->toBe(0);
        } else {
            expect($b['error'] ?? '')->toContain('already resolved')
                ->and(RewardAdjustment::query()->count())->toBe(0)
                ->and((int) RewardPointMovement::query()->where('kind', 'adjust')->sum('delta'))->toBe(-10);
        }

        $buckets = RewardPointLedger::balancesFor('user', $memberId, $program->family_key, 'pts', CarbonImmutable::parse('2026-06-18T00:00:00Z'));

        expect($buckets->available)->toBe(0)
            ->and($buckets->reserved)->toBe(0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('serializes reversal and refund without resurrecting corrected credit', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('corrrevref');

    try {
        [$program, , $memberId] = raceSeedProgram('race-crevref', 'r4');

        $reader = new FakeRewardSourceFactReader;
        $reader->seed(RewardLedgerFixtures::fact('src-race-crevref-1', $memberId));

        $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $program->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-race-crevref-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        );

        $staff = RewardLedgerFixtures::staffId();

        (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle($result->award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

        DebitRewardPointsAction::run('user', $memberId, $program->family_key, 'pts', 6, 'spend:race-crevref-1', 'spend', null, CarbonImmutable::parse('2026-06-16T12:00:00Z'));

        [$a, $b] = runLedgerRacePair($database, ['reverse', 'refund'], [
            'reverse' => [
                'award_id' => (string) $result->award->getKey(),
                'staff_id' => $staff,
                'decided_at' => '2026-06-17T00:00:00Z',
                'voidable' => [],
            ],
            'refund' => [
                'linked_aggregate' => 'spend:race-crevref-1',
                'points' => 6,
                'refund_prefix' => 'refund:race-crevref-1',
                'same_key' => true,
                'occurred_at' => '2026-06-17T00:00:00Z',
            ],
        ], 'corrrevref');

        assertLedgerWorkersExited($a, $b);

        Assert::assertTrue($a['ok'] ?? false, 'Reverse worker failed: ' . ($a['error'] ?? json_encode($a)));

        expect(RewardAward::query()->firstOrFail()->status)->toBe(RewardAwardStatus::Reversed);

        if (($b['ok'] ?? false) === true) {
            expect(RewardAdjustment::query()->count())->toBe(0)
                ->and((int) RewardPointMovement::query()->where('kind', 'adjust')->sum('delta'))->toBe(-10);
        } else {
            expect($b['error'] ?? '')->toContain('reversed award');

            $dispute = RewardAdjustment::query()->firstOrFail();

            expect($dispute->amount_snapshot['consumed_points'])->toBe(6)
                ->and($dispute->amount_snapshot['clawed_points'])->toBe(4)
                ->and(RewardPointMovement::query()->where('kind', 'refund')->count())->toBe(0);
        }

        $buckets = RewardPointLedger::balancesFor('user', $memberId, $program->family_key, 'pts', CarbonImmutable::parse('2026-06-18T00:00:00Z'));

        expect($buckets->available)->toBe(0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});

it('waits for an in-flight award insert before applying confirmed fraud', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('fraudrecheck');

    try {
        [$program, , $memberId] = raceSeedProgram('race-fraud', 'r1');
        $source = 'src-race-fraud-recheck-1';
        [$evaluation, $recheck] = runLedgerRacePair($database, ['evaluate-fraud-race', 'recheck-fraud-race'], [
            'program_id' => (string) $program->getKey(),
            'recipient_id' => $memberId,
            'source' => $source,
            'decision' => '2026-06-15T00:00:00Z',
            'fact' => raceFactPayload($source, $memberId),
        ], 'fraudrecheck');

        assertLedgerWorkersExited($evaluation, $recheck);
        Assert::assertTrue($evaluation['ok'] ?? false, 'Evaluation worker failed: ' . ($evaluation['error'] ?? json_encode($evaluation)));
        Assert::assertTrue($recheck['ok'] ?? false, 'Recheck worker failed: ' . ($recheck['error'] ?? json_encode($recheck)));

        $award = RewardAward::query()->where('source_business_key', $source)->sole();

        expect($evaluation['observed_wait'])->toBeTrue()
            ->and($award->status)->toBe(RewardAwardStatus::Reversed)
            ->and($award->entries()->count())->toBe(2)
            ->and(RewardSourceComponentClaim::query()->where('source_business_key', $source)->count())->toBe(1);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});
