<?php

declare(strict_types=1);

use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardPayeeStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerWorkerDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config()->set('rewards.owner.enabled', false);

    $config = RewardLedgerWorkerDb::connectionConfig();
    $socket = @fsockopen((string) $config['host'], (int) $config['port'], $errno, $errstr, 2);

    if ($socket === false) {
        $this->markTestSkipped('Isolated PostgreSQL fixture at 127.0.0.1:45432 is unavailable.');
    }

    fclose($socket);
});

function payoutRaceReadyDir(string $case): string
{
    $token = ParallelTesting::token();
    $dir = sys_get_temp_dir() . '/rewards-payout-race-' . ($token !== false ? $token : 'serial') . '-' . $case . '-' . getmypid();

    if (! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    foreach (glob($dir . '/ready-*') ?: [] as $stale) {
        unlink($stale);
    }

    return $dir;
}

function runPayoutRacePair(string $database, string $payload, string $case): array
{
    $readyDir = payoutRaceReadyDir($case);
    file_put_contents($readyDir . '/payload.json', $payload);

    $worker = __DIR__ . '/RewardPayoutRaceWorker.php';

    $make = fn (int $slot, string $mode): Process => new Process([
        PHP_BINARY,
        $worker,
        '--database=' . $database,
        '--mode=' . $mode,
        '--ready-dir=' . $readyDir,
        '--slot=' . $slot,
    ], timeout: 120);

    $first = $make(0, 'payout-cancel');
    $second = $make(1, 'payout-confirm');
    $first->start();
    $second->start();
    $first->wait();
    $second->wait();

    $decode = static function (Process $process): array {
        $output = mb_trim($process->getOutput());

        if ($output === '') {
            return ['ok' => false, 'error' => mb_substr(mb_trim($process->getErrorOutput()), 0, 400)];
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($output, true);

        return is_array($decoded)
            ? $decoded
            : ['ok' => false, 'error' => 'Worker output was not JSON: ' . mb_substr($output, 0, 200)];
    };

    return [$decode($first), $decode($second)];
}

it('serializes concurrent cancel and confirm into exactly one terminal payout outcome', function (): void {
    [$database, $previous] = RewardLedgerWorkerDb::setUp('payoutrace');

    try {
        $staff = (string) Str::uuid();
        $requester = (string) Str::uuid();
        $approver = (string) Str::uuid();
        $confirmer = (string) Str::uuid();
        $recipient = (string) Str::uuid();

        $program = RewardProgram::factory()->create([
            'mode' => RewardProgramMode::Cash,
            'status' => RewardProgramStatus::Active,
        ]);

        $award = RewardAward::factory()->create([
            'program_id' => $program->getKey(),
            'recipient_type' => 'user',
            'recipient_id' => $recipient,
            'component' => RewardComponent::Cash,
            'status' => RewardAwardStatus::Approved,
            'amount_snapshot' => ['type' => 'cash', 'minor_units' => 100, 'currency' => 'MYR'],
            'approved_at' => CarbonImmutable::parse('2026-06-16T00:00:00Z'),
        ]);

        $payee = RewardPayee::factory()->create([
            'recipient_type' => 'user',
            'recipient_id' => $recipient,
            'method' => 'manual',
            'status' => RewardPayeeStatus::Verified,
            'verified_by' => $staff,
            'verified_at' => CarbonImmutable::parse('2026-06-16T00:00:00Z'),
        ]);

        RecordRewardFundingSourceAction::run('race-payout-source', 'MYR', 1000, 'user', $staff, 'staff');
        RecordRewardFundingAction::run((string) $program->getKey(), 'MYR', 1000, 'race-payout-source', 'user', $staff, 'staff');

        RewardBudgetLedger::append(
            RewardBudgetMovementKind::Reserve,
            'reserve:' . $award->getKey() . ':attempt:1',
            (string) $program->getKey(),
            'MYR',
            100,
            (string) $award->getKey(),
            'user',
            $staff,
            'staff',
            CarbonImmutable::parse('2026-06-16T01:00:00Z'),
        );

        $request = RewardPayoutRequest::factory()->create([
            'award_id' => $award->getKey(),
            'binding_key' => 'award:' . $award->getKey(),
            'payee_id' => $payee->getKey(),
            'program_id' => $program->getKey(),
            'amount_minor' => 100,
            'fee_minor' => 0,
            'fee_payer' => 'program',
            'currency' => 'MYR',
            'status' => RewardPayoutRequestStatus::Submitted,
            'external_payout_id' => 'manual:race-payout',
            'submitted_at' => CarbonImmutable::parse('2026-06-16T02:00:00Z'),
            'requested_by_type' => 'user',
            'requested_by_id' => $requester,
            'requested_by_role' => 'staff',
            'approved_by' => $approver,
            'approved_at' => CarbonImmutable::parse('2026-06-16T01:30:00Z'),
        ]);

        $payload = json_encode([
            'request_id' => (string) $request->getKey(),
            'actor_id' => $confirmer,
            'staff_id' => $staff,
        ], JSON_THROW_ON_ERROR);

        [$cancel, $confirm] = runPayoutRacePair($database, $payload, 'cancel-confirm');

        Assert::assertTrue($cancel['ok'] || $confirm['ok'], 'Both payout race workers failed: ' . json_encode([$cancel, $confirm], JSON_THROW_ON_ERROR));
        Assert::assertFalse($cancel['ok'] && $confirm['ok'], 'Cancel and confirm both reported success.');

        $final = $request->refresh();
        $balances = RewardBudgetLedger::balances((string) $program->getKey(), 'MYR');

        expect($final->status)->toBeIn([RewardPayoutRequestStatus::Cancelled, RewardPayoutRequestStatus::Confirmed])
            ->and($balances['reserved'])->toBe(0);

        if ($final->status === RewardPayoutRequestStatus::Confirmed) {
            expect($balances['net_spent'])->toBe(100)
                ->and($confirm['ok'])->toBeTrue()
                ->and($cancel['ok'])->toBeFalse();
        } else {
            expect($balances['net_spent'])->toBe(0)
                ->and($cancel['ok'])->toBeTrue()
                ->and($confirm['ok'])->toBeFalse();
        }

        expect(DB::table((new RewardBudgetMovement)->getTable())
            ->where('award_id', $award->getKey())
            ->where('kind', RewardBudgetMovementKind::Spend->value)
            ->count())->toBe($final->status === RewardPayoutRequestStatus::Confirmed ? 1 : 0);
    } finally {
        RewardLedgerWorkerDb::tearDown($database, $previous);
    }
});
