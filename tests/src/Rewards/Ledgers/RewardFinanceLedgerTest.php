<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use AIArmada\Rewards\Contracts\RewardReadinessChecker;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardPayoutInstruction;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Drivers\NullRewardPayoutExecutor;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardPayeeStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Enums\RewardRecoveryStatus;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Actions\ReverseRewardFulfillmentAction;
use AIArmada\Rewards\Features\Entitlements\Actions\SettleRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Actions\WriteOffRewardRecoveryAction;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardRecovery;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardAwardReadinessMapper;
use AIArmada\Rewards\Features\Finance\Actions\ApproveRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Actions\RegisterRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RejectRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetBucket;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardFinancialReadinessChecker;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardReadinessChecker;
use AIArmada\Rewards\Features\Points\Actions\CreditRewardPointsAction;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Queries\PointLedgerRewardReservationResolver;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Support\RewardPublishAssembler;
use AIArmada\Rewards\Support\RewardRuleValidator;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use AIArmada\Rewards\Tests\Ledgers\Support\ScriptedPayoutExecutor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function financeLedgerProgram(string $prefix, int $fundedMinor = 10000): array
{
    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Cash);
    $funder = RewardLedgerFixtures::staffId();

    RecordRewardFundingSourceAction::run(
        'TREASURY-' . $prefix,
        'MYR',
        $fundedMinor,
        'user',
        $funder,
        'staff',
        ['document' => 'treasury-receipt-1'],
        CarbonImmutable::parse('2026-06-02T00:00:00Z'),
    );

    RecordRewardFundingAction::run(
        (string) $program->getKey(),
        'MYR',
        $fundedMinor,
        'TREASURY-' . $prefix,
        'user',
        $funder,
        'staff',
        ['document' => 'treasury-receipt-1'],
        CarbonImmutable::parse('2026-06-02T00:00:00Z'),
    );

    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    return [$program, $version];
}

it('rejects pending payee registrations and never touches verified rows', function (): void {
    $memberId = (string) Str::uuid();
    $staffId = RewardLedgerFixtures::staffId();

    $pending = RegisterRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'op-ref-9',
        'Desk 9',
        'user',
        $memberId,
        'member',
    );

    $rejected = RejectRewardPayeeAction::run(
        $pending,
        'user',
        $staffId,
        'staff',
        'Account holder name mismatch.',
    );

    expect($rejected->status)->toBe(RewardPayeeStatus::Rejected)
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($rejected->evidence['rejection_reason'] ?? null)->toBe('Account holder name mismatch.');

    $verified = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'op-ref-9',
        'Desk 9',
        'user',
        $staffId,
        'staff',
    );

    expect(fn () => RejectRewardPayeeAction::run($verified, 'user', $staffId, 'staff', 'Too late.'))
        ->toThrow(InvalidArgumentException::class, 'Only a pending payee registration can be rejected.');
});

it('reverses a confirmed cash payout through recovery and settles the budget', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);
    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'pending', externalPayoutId: 'op-cashrec', externalReferenceId: 'backing-cashrec', externalProvider: 'scripted', externalReference: 'REF-1'),
    ]));

    [$program, $version] = financeLedgerProgram('fin-cashrec');
    $staff = RewardLedgerFixtures::staffId();
    $verifier = RewardLedgerFixtures::staffId();
    $requester = RewardLedgerFixtures::staffId();
    $approver = RewardLedgerFixtures::staffId();
    $confirmer = RewardLedgerFixtures::staffId();
    $memberId = (string) Str::uuid();

    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-cashrec-1', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader))->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-fin-cashrec-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $payee = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'ACCT-R',
        'Desk R',
        'user',
        $verifier,
        'staff',
        null,
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $transition = new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader);

    $approved = $transition->handle(
        $result->award,
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'policy-ok',
        null,
        null,
        CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );

    $request = RequestRewardPayoutAction::run(
        (string) $approved->getKey(),
        $payee,
        'manual',
        'program',
        'user',
        $requester,
        'staff',
        null,
        CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );
    $request = ApproveRewardPayoutAction::run(
        $request,
        'user',
        $approver,
        'staff',
        'finance-ok',
        CarbonImmutable::parse('2026-06-17T01:00:00Z'),
    );
    $request = SubmitRewardPayoutAction::run(
        $request,
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-18T00:00:00Z'),
    );

    expect(fn () => $transition->handle(
        $approved,
        RewardAwardStatus::Fulfilled,
        'user',
        $staff,
        'staff',
        'paid-pending-confirm',
        null,
        null,
        CarbonImmutable::parse('2026-06-18T01:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'payout-not-confirmed:submitted');

    $request = ConfirmRewardPayoutAction::run(
        $request,
        ['bank_reference' => 'BANK-R'],
        'user',
        $confirmer,
        'staff',
        CarbonImmutable::parse('2026-06-19T00:00:00Z'),
    );

    $fulfilled = $transition->handle(
        $approved,
        RewardAwardStatus::Fulfilled,
        'user',
        $staff,
        'staff',
        'paid',
        null,
        null,
        CarbonImmutable::parse('2026-06-19T01:00:00Z'),
    );

    $outcome = ReverseRewardFulfillmentAction::run(
        $fulfilled,
        'user',
        $staff,
        'staff',
        'source-invalid',
        null,
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    expect($outcome['award']->status)->toBe(RewardAwardStatus::Reversed)
        ->and($outcome['recovery_ids'])->toHaveCount(1);

    $recovery = RewardRecovery::query()->whereKey($outcome['recovery_ids'][0])->firstOrFail();

    expect($recovery->status)->toBe(RewardRecoveryStatus::Open)
        ->and($recovery->amount_minor)->toBe(100);

    expect(fn () => SettleRewardRecoveryAction::run(
        $recovery,
        [],
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-21T00:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'recovery_proof');

    $settled = SettleRewardRecoveryAction::run(
        $recovery,
        ['recovery_proof' => ' BANK-RETURN-1 ', 'actor_id' => 'forged'],
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-21T00:00:00Z'),
    );

    expect($settled->status)->toBe(RewardRecoveryStatus::Settled)
        ->and($settled->evidence['settlement']['recovery_proof'])->toBe('BANK-RETURN-1')
        ->and($settled->evidence['settlement']['actor_id'])->toBe($staff)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000]);

    $budget = app(RewardBudgetApi::class);
    $budget->recoverConfirmedSpend(
        (string) $program->getKey(),
        (string) $settled->currency,
        (string) $settled->award_id,
        (int) $settled->amount_minor,
        (string) $settled->recovery_key,
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-21T01:00:00Z'),
    );

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))
        ->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000]);

    expect(fn () => $budget->recoverConfirmedSpend(
        (string) $program->getKey(),
        (string) $settled->currency,
        (string) $settled->award_id,
        99,
        (string) $settled->recovery_key,
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-21T02:00:00Z'),
    ))->toThrow(InvalidArgumentException::class, 'different terms');

    $written = WriteOffRewardRecoveryAction::run(
        OpenRewardRecoveryAction::run(
            $fulfilled->refresh(),
            'dispute',
            null,
            null,
            null,
            null,
            50,
            'pts',
            'user',
            $staff,
            'staff',
            'small-loss',
            null,
            CarbonImmutable::parse('2026-06-22T00:00:00Z'),
        ),
        'user',
        $staff,
        'staff',
        'unrecoverable',
        CarbonImmutable::parse('2026-06-23T00:00:00Z'),
    );

    expect($written->status)->toBe(RewardRecoveryStatus::WrittenOff)
        ->and($written->evidence['writeoff']['actor_id'])->toBe($staff);
});

it('expires due point lots through the operator command, idempotently', function (): void {
    [$program] = RewardLedgerFixtures::seedVersionedProgram('expiry-proof', RewardProgramMode::Points);
    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    $memberId = (string) Str::uuid();

    CreditRewardPointsAction::run(
        'user',
        $memberId,
        $program->family_key,
        'pts',
        100,
        CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        null,
        (string) $program->getKey(),
        'seed:expiry-' . $memberId,
        'system',
        null,
        'test-seed',
        CarbonImmutable::parse('2026-06-01T00:00:00Z'),
    );

    $exit = Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    expect($exit)->toBe(0)
        ->and(RewardPointLot::query()->where('recipient_id', $memberId)->whereNotNull('expired_at')->count())->toBe(1);

    $buckets = RewardPointLedger::balancesFor('user', $memberId, (string) $program->family_key, 'pts', CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    expect($buckets->available)->toBe(0);

    $again = Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    expect($again)->toBe(0)
        ->and(Artisan::output())->toContain('0 lot movements');

    CreditRewardPointsAction::run(
        'user',
        $memberId,
        $program->family_key,
        'pts',
        50,
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
        CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        null,
        (string) $program->getKey(),
        'seed:expiry-fresh-' . $memberId,
        'system',
        null,
        'test-seed',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    Artisan::call('rewards:expire-point-lots', ['--as-of' => '2026-06-16T00:00:00Z']);

    $kept = RewardPointLedger::balancesFor('user', $memberId, (string) $program->family_key, 'pts', CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    expect($kept->available)->toBe(50);
});

it('refuses an unparseable expiry timestamp', function (): void {
    expect(Artisan::call('rewards:expire-point-lots', ['--as-of' => 'not-a-date']))->toBe(2);
});

it('fails closed when no payout executor is bound', function (): void {
    $request = new RewardPayoutInstruction(
        id: 'request',
        awardId: 'award',
        programId: 'program',
        payeeId: 'payee',
        currency: 'MYR',
        amountMinor: 100,
        feeMinor: 0,
        feePayer: 'program',
        processor: 'manual',
        operationKey: 'operation',
        firstReference: 'reference',
        payeeSnapshot: [],
        status: 'approved',
    );
    $executor = new NullRewardPayoutExecutor;

    expect(fn () => $executor->submit($request))->toThrow(InvalidArgumentException::class, 'no RewardPayoutExecutor is bound')
        ->and(fn () => $executor->cancel($request))->toThrow(InvalidArgumentException::class, 'no RewardPayoutExecutor is bound')
        ->and(fn () => $executor->status($request))->toThrow(InvalidArgumentException::class, 'no RewardPayoutExecutor is bound')
        ->and(fn () => $executor->settle($request, 'confirmed'))->toThrow(InvalidArgumentException::class, 'no RewardPayoutExecutor is bound');
});

it('evaluates queued business keys through the entitlement job', function (): void {
    [$program, $version, $enrollment, $memberId] = RewardLedgerFixtures::seedActiveEnrolled('fin-job');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-job-1', $memberId));

    (new EvaluateRewardEntitlementJob('src-fin-job-1'))->handle(
        $reader,
        new EvaluateRewardEntitlementAction($reader),
    );

    expect(RewardAward::query()->where('source_business_key', 'src-fin-job-1')->count())->toBe(1);

    (new EvaluateRewardEntitlementJob('src-fin-job-unknown'))->handle(
        $reader,
        new EvaluateRewardEntitlementAction($reader),
    );

    expect(RewardAward::query()->where('source_business_key', 'src-fin-job-unknown')->count())->toBe(0);
});

it('fans serialized evaluation out to each program owner without an ambient owner', function (): void {
    [$owned, $global, $memberId] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('fin-sys');

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-sys-1', $memberId));
    app()->instance(RewardSourceFactReader::class, $reader);

    EvaluateRewardEntitlementJob::dispatchSync('src-fin-sys-1', systemEnumeration: true);

    $awardedProgramIds = RewardAward::query()
        ->where('source_business_key', 'src-fin-sys-1')
        ->pluck('program_id')
        ->sort()
        ->values()
        ->all();

    expect($awardedProgramIds)->toBe(collect([$owned, $global])
        ->map(fn ($program): string => (string) $program->getKey())
        ->sort()
        ->values()
        ->all());
});

it('restores a serialized dispatch owner instead of fanning out to other tenants', function (): void {
    [$owned, , $memberId] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('fin-scope');

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(User::factory()->create()));

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-scope-1', $memberId));
    app()->instance(RewardSourceFactReader::class, $reader);

    $job = new EvaluateRewardEntitlementJob('src-fin-scope-1');
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $restored = unserialize(serialize($job));
    expect($restored->ownerContext())->toEqual($job->ownerContext())
        ->and($restored->uniqueId())->toBe($job->uniqueId())
        ->and((new EvaluateRewardEntitlementJob('src-fin-scope-1', systemEnumeration: true))->uniqueId())->not->toBe($job->uniqueId());

    $restored->handle($reader, new EvaluateRewardEntitlementAction($reader));

    expect(RewardAward::query()
        ->where('source_business_key', 'src-fin-scope-1')
        ->where('program_id', $owned->getKey())
        ->exists())->toBeFalse();
});

it('assembles publish payloads from structured controls without hand-written JSON', function (): void {
    $payload = RewardPublishAssembler::assemble(RewardProgramMode::Points, [
        'eligibility_outcomes' => ['contribution', 'attendance'],
        'eligibility_categories' => '',
        'min_verification' => 'accepted',
        'first_only' => false,
        'exclude_self_credit' => true,
        'require_enrollment' => true,
        'require_claimed_identity' => true,
        'preclaim_lookback_days' => 30,
        'hold_days' => 0,
        'cap_scope_1' => 'recipient_source_component',
        'cap_limit_1' => 1,
        'ambiguous_device' => true,
        'manual_review_outcomes' => [],
        'terms_label' => 'Member terms',
        'terms_version_label' => 'v1',
        'terms_body' => 'Earn only on verified eligible outcomes.',
        'terms_earn_basis' => 'Verified eligible outcomes only.',
        'terms_changes' => 'Changes apply prospectively after reacceptance.',
        'terms_no_ranking' => 'No public ranking.',
        'points_amount' => 10,
        'points_unit' => 'pts',
    ]);

    expect((new RewardRuleValidator)->errors($payload['rules'], RewardProgramMode::Points, 'fin-assemble'))->toBe([])
        ->and((new RewardRuleValidator)->termsErrors($payload['terms'], $payload['rules']))->toBe([])
        ->and($payload['rules']['components'][0]['points'])->toBe(10);
});

it('voids only failed-and-resolved point reservations', function (): void {
    $resolver = new PointLedgerRewardReservationResolver;

    expect($resolver->mayVoidReservation(''))->toBeFalse()
        ->and($resolver->mayVoidReservation('res-never-seen'))->toBeTrue();
});

it('freezes recovery economics at opening time', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);

    [$program, $version] = financeLedgerProgram('fin-frozen');
    $staff = RewardLedgerFixtures::staffId();
    $memberId = (string) Str::uuid();

    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-frozen-1', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader))->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-fin-frozen-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $recovery = OpenRewardRecoveryAction::run(
        $result->award,
        'dispute',
        null,
        null,
        null,
        null,
        100,
        'MYR',
        'user',
        $staff,
        'staff',
        'duplicate-send',
        null,
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    expect(fn () => $recovery->forceFill(['amount_minor' => 1])->save())
        ->toThrow(LogicException::class, 'frozen at opening time');
});

it('reads a currency budget in one statement with a consistent zero balance for an unused program', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);

    [$program] = financeLedgerProgram('single-budget-read');
    $id = (string) $program->getKey();

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $balances = RewardBudgetLedger::balances($id, ' myr ');
        expect($balances)->toBe(['funded' => 10000, 'reserved' => 0, 'net_spent' => 0, 'available' => 10000])
            ->and($connection->getQueryLog())->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect(RewardBudgetLedger::balances((string) Str::uuid(), 'MYR'))
        ->toBe(['funded' => 0, 'reserved' => 0, 'net_spent' => 0, 'available' => 0]);
});

it('keeps the budget bucket counters equal to the append-only ledger sums', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);

    [$program] = financeLedgerProgram('bucket-integrity', 5000);

    $decided = CarbonImmutable::parse('2026-06-20T00:00:00Z');

    DB::transaction(static function () use ($program, $decided): void {
        $funded = RewardBudgetLedger::lockFunding((string) $program->getKey(), 'MYR');

        RewardBudgetLedger::append(
            RewardBudgetMovementKind::Reserve,
            'bucket-integrity:reserve',
            (string) $program->getKey(),
            'MYR',
            1200,
            null,
            'user',
            RewardLedgerFixtures::staffId(),
            'staff',
            $decided,
        );

        RewardBudgetLedger::append(
            RewardBudgetMovementKind::Release,
            'bucket-integrity:release',
            (string) $program->getKey(),
            'MYR',
            200,
            null,
            'user',
            RewardLedgerFixtures::staffId(),
            'staff',
            $decided,
        );

        expect($funded)->toBe(5000)
            ->and(RewardBudgetLedger::lockedBalances((string) $program->getKey(), 'MYR'))->toBe([
                'funded' => 5000,
                'reserved' => 1000,
                'net_spent' => 0,
                'available' => 4000,
            ]);
    });

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))->toBe([
        'funded' => 5000,
        'reserved' => 1000,
        'net_spent' => 0,
        'available' => 4000,
    ]);
});

it('rolls back funding and budget movements when persistence is cancelled', function (): void {
    [$program] = RewardLedgerFixtures::seedVersionedProgram('cancelled-finance', RewardProgramMode::Cash);
    $id = (string) $program->getKey();
    $staff = RewardLedgerFixtures::staffId();

    RewardFundingSource::creating(static fn (RewardFundingSource $source): ?bool => $source->source_ref === 'cancelled-source' ? false : null);

    try {
        expect(fn () => RecordRewardFundingSourceAction::run('cancelled-source', 'MYR', 100, 'user', $staff, 'staff'))
            ->toThrow(RuntimeException::class, 'Funding source creation was cancelled.');

        expect(RewardFundingSource::query()->where('source_ref', 'cancelled-source')->exists())->toBeFalse();

        RecordRewardFundingSourceAction::run('valid-source', 'MYR', 100, 'user', $staff, 'staff');
        RewardFundingEntry::creating(static fn (): bool => false);

        expect(fn () => RecordRewardFundingAction::run($id, 'MYR', 100, 'valid-source', 'user', $staff, 'staff'))
            ->toThrow(RuntimeException::class, 'Funding allocation creation was cancelled.');

        expect(RewardFundingEntry::query()->where('program_id', $id)->count())->toBe(0)
            ->and(RewardBudgetBucket::query()->where('program_id', $id)->count())->toBe(0);
    } finally {
        RewardFundingSource::flushEventListeners();
        RewardFundingEntry::flushEventListeners();
        RewardFundingSource::clearBootedModels();
    }

    RewardBudgetBucket::updating(static fn (): bool => false);

    try {
        expect(fn () => DB::transaction(fn () => RewardBudgetLedger::append(
            RewardBudgetMovementKind::Reserve,
            'cancelled-budget-movement',
            $id,
            'MYR',
            20,
            null,
            'user',
            $staff,
            'staff',
            CarbonImmutable::now(),
        )))->toThrow(RuntimeException::class, 'Budget movement counter update was cancelled.');

        expect(RewardBudgetMovement::query()->where('program_id', $id)->count())->toBe(0);
    } finally {
        RewardBudgetBucket::flushEventListeners();
        RewardBudgetBucket::clearBootedModels();
    }
});

it('releases unconsumed cash obligations when approved cash awards reverse or correct', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);

    $staff = RewardLedgerFixtures::staffId();
    $at = CarbonImmutable::parse('2026-06-17T00:00:00Z');

    foreach ([RewardAwardStatus::Reversed, RewardAwardStatus::Corrected] as $target) {
        [$program] = financeLedgerProgram('fin-obligation-' . mb_strtolower($target->value), 1000);
        $award = RewardAward::factory()->create([
            'program_id' => $program->getKey(),
            'component' => RewardComponent::Cash,
            'status' => RewardAwardStatus::Approved,
            'recipient_type' => 'user',
            'recipient_id' => (string) Str::uuid(),
            'amount_snapshot' => ['type' => 'cash', 'minor_units' => 100, 'currency' => 'MYR'],
            'approved_at' => $at,
        ]);
        app(RewardBudgetApi::class)->reserveObligation((string) $program->getKey(), 'MYR', (string) $award->getKey(), 100, 0, 'system', null, 'system', $at);
        $award->forceFill(['obligation_epoch' => 0, 'obligated_minor' => 100])->save();

        expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(100);

        $moved = TransitionRewardAwardAction::run(
            $award,
            $target,
            'user',
            $staff,
            'staff',
            'source-error',
            null,
            null,
            $at->addDay(),
        );

        expect($moved->status)->toBe($target)
            ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))->toBe([
                'funded' => 1000,
                'reserved' => 0,
                'net_spent' => 0,
                'available' => 1000,
            ]);
    }
});

it('reverses an approved cash award whose payout is already confirmed', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);
    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'pending', externalPayoutId: 'op-approved-paid', externalReferenceId: 'backing-approved-paid', externalProvider: 'scripted', externalReference: 'APPROVED-PAID-REF'),
    ]));

    [$program, $version] = financeLedgerProgram('fin-approved-reverse');
    $staff = RewardLedgerFixtures::staffId();
    $verifier = RewardLedgerFixtures::staffId();
    $requester = RewardLedgerFixtures::staffId();
    $approver = RewardLedgerFixtures::staffId();
    $confirmer = RewardLedgerFixtures::staffId();
    $memberId = (string) Str::uuid();

    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-fin-approved-reverse-1', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader))->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-fin-approved-reverse-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $payee = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'ACCT-AR',
        'Desk AR',
        'user',
        $verifier,
        'staff',
        null,
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    $transition = new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader);
    $approved = $transition->handle(
        $result->award,
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'policy-ok',
        null,
        null,
        CarbonImmutable::parse('2026-06-17T00:00:00Z'),
    );
    $request = RequestRewardPayoutAction::run((string) $approved->getKey(), $payee, 'manual', 'program', 'user', $requester, 'staff', null, CarbonImmutable::parse('2026-06-17T00:00:00Z'));
    $request = ApproveRewardPayoutAction::run($request, 'user', $approver, 'staff', 'finance-ok', CarbonImmutable::parse('2026-06-17T01:00:00Z'));
    $request = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-18T00:00:00Z'));
    $request = ConfirmRewardPayoutAction::run($request, ['bank_reference' => 'APPROVED-PAID-REF'], 'user', $confirmer, 'staff', CarbonImmutable::parse('2026-06-19T00:00:00Z'));

    expect($request->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($approved->refresh()->status)->toBe(RewardAwardStatus::Approved);

    $outcome = ReverseRewardFulfillmentAction::run($approved, 'user', $staff, 'staff', 'source-invalid', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'));

    expect($outcome['award']->status)->toBe(RewardAwardStatus::Reversed)
        ->and($outcome['recovery_ids'])->toHaveCount(1);

    $recovery = RewardRecovery::query()->whereKey($outcome['recovery_ids'][0])->firstOrFail();

    expect($recovery->amount_minor)->toBe(100);

    $settled = SettleRewardRecoveryAction::run($recovery, ['recovery_proof' => 'APPROVED-RETURN'], 'user', $staff, 'staff', CarbonImmutable::parse('2026-06-21T00:00:00Z'));

    expect($settled->status)->toBe(RewardRecoveryStatus::Settled)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR'))->toBe([
            'funded' => 10000,
            'reserved' => 0,
            'net_spent' => 0,
            'available' => 10000,
        ]);
});

it('requires funding to cover program-paid payout fees at cash approval', function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);

    $memberId = (string) Str::uuid();
    $staff = RewardLedgerFixtures::staffId();
    $catalog = new FeeSchedulePayoutMethodCatalog;
    $checker = new FundedRewardFinancialReadinessChecker($catalog);

    $makeAward = static function (string $prefix, int $funded) use ($memberId): array {
        [$program] = financeLedgerProgram($prefix, $funded);
        $award = RewardAward::factory()->create([
            'program_id' => $program->getKey(),
            'component' => RewardComponent::Cash,
            'status' => RewardAwardStatus::Held,
            'recipient_type' => 'user',
            'recipient_id' => $memberId,
            'amount_snapshot' => ['type' => 'cash', 'minor_units' => 1000, 'currency' => 'MYR'],
        ]);

        return [$program, $award];
    };

    RewardPayee::factory()->create([
        'recipient_type' => 'user',
        'recipient_id' => $memberId,
        'method' => 'fee-rail',
        'status' => RewardPayeeStatus::Verified,
        'verified_at' => CarbonImmutable::parse('2026-06-16T00:00:00Z'),
        'verified_by' => $staff,
    ]);

    [, $shortAward] = $makeAward('fin-fee-short', 1050);
    [, $fullAward] = $makeAward('fin-fee-full', 1100);

    $short = $checker->canApproveFinancial(RewardAwardReadinessMapper::award($shortAward));
    $full = $checker->canApproveFinancial(RewardAwardReadinessMapper::award($fullAward));

    expect($short->ready)->toBeFalse()
        ->and($short->blockers)->toContain('insufficient-confirmed-funding')
        ->and($full->ready)->toBeTrue();
});

final class FeeSchedulePayoutMethodCatalog implements RewardPayoutMethodCatalog
{
    public function registered(): array
    {
        return ['fee-rail'];
    }

    public function isRegistered(string $method): bool
    {
        return $method === 'fee-rail';
    }

    public function isManual(string $method): bool
    {
        return false;
    }

    public function isSupported(string $method): bool
    {
        return $method === 'fee-rail';
    }

    public function describe(): array
    {
        return [
            'fee-rail' => [
                'registered' => true,
                'manual' => false,
                'supported' => true,
                'missing_credentials' => [],
            ],
        ];
    }

    public function missingCredentials(string $method): array
    {
        return $this->isRegistered($method) ? [] : ['missing'];
    }

    public function feeFor(string $method, int $amountMinor, string $currency): int
    {
        if (! $this->isRegistered($method)) {
            throw new InvalidArgumentException("Payout method [{$method}] is not registered.");
        }

        return $amountMinor > 0 ? 100 : 0;
    }

    public function detailsFor(string $method, string $accountRef, array $audit = []): array
    {
        return $audit;
    }

    public function destinationRefFor(string $method, array $details): ?string
    {
        return null;
    }

    public function validateDestination(string $method, array $details): array
    {
        return [];
    }
}
