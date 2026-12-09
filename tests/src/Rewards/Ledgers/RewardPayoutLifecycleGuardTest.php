<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReadinessChecker;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\ApplyRewardSourceCorrectionsAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Actions\ApproveRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\CancelRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ConfirmRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\ReconcileRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingAction;
use AIArmada\Rewards\Features\Finance\Actions\RecordRewardFundingSourceAction;
use AIArmada\Rewards\Features\Finance\Actions\RegisterRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardFinancialReadinessChecker;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardReadinessChecker;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\InspectingPayoutExecutor;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    app()->bind(RewardReadinessChecker::class, FundedRewardReadinessChecker::class);
    app()->bind(RewardFinancialReadinessChecker::class, FundedRewardFinancialReadinessChecker::class);
});

/**
 * @return array{0: RewardProgram, 1: RewardAward, 2: string, 3: string}
 */
function payoutLifecycleHarness(string $prefix): array
{
    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Cash);
    $program = RewardLedgerFixtures::forceActive($program);

    $memberId = (string) Str::uuid();
    $staff = RewardLedgerFixtures::staffId();
    $reader = new FakeRewardSourceFactReader;

    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z'),
    );

    RecordRewardFundingSourceAction::run('life-src-' . $prefix, 'MYR', 100000, 'user', $staff, 'staff');
    RecordRewardFundingAction::run((string) $program->getKey(), 'MYR', 100000, 'life-src-' . $prefix, 'user', $staff, 'staff');

    $reader->seed(RewardLedgerFixtures::fact('life-src-' . $prefix . '-1', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'life-src-' . $prefix . '-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $award = $result->award->refresh();

    RegisterRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'life-acct-' . $prefix,
        'Manual handoff',
        'user',
        $memberId,
        'member',
    );

    VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'life-acct-' . $prefix,
        'Manual handoff',
        'user',
        $staff,
        'staff',
    );

    $award = (new TransitionRewardAwardAction(app(FundedRewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
        $award,
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'verified-ok',
        null,
        'life-op:' . $prefix,
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    return [$program->refresh(), $award->refresh(), $memberId, $staff];
}

function payoutLifecycleRequest(array $harness, string $prefix): RewardPayoutRequest
{
    [, $award, $memberId, $staff] = $harness;

    $payee = RewardPayee::query()
        ->where('recipient_id', $memberId)
        ->where('status', 'verified')
        ->firstOrFail();

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        $payee,
        'manual',
        'program',
        'user',
        $staff,
        'staff',
        null,
        CarbonImmutable::parse('2026-06-16T01:00:00Z'),
    );

    return ApproveRewardPayoutAction::run(
        $request,
        'user',
        (string) Str::uuid(),
        'staff',
        'finance-ok',
        CarbonImmutable::parse('2026-06-16T02:00:00Z'),
    );
}

it('cancels an approved payout directly without a provider operation', function (): void {
    $harness = payoutLifecycleHarness('life-direct');
    [$program] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-direct');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);

    $cancelled = CancelRewardPayoutAction::run($request, 'user', $harness[3], 'staff', 'recipient-asked');

    expect($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled)
        ->and($cancelled->binding_key)->toBeNull()
        ->and($executor->cancelStatuses)->toBe([])
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);

    $replacement = RequestRewardPayoutAction::run(
        (string) $harness[1]->getKey(),
        RewardPayee::query()->where('recipient_id', $harness[2])->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $harness[3],
        'staff',
    );

    expect($replacement->getKey())->not->toBe($cancelled->getKey())
        ->and($replacement->status)->toBe(RewardPayoutRequestStatus::Requested)
        ->and($replacement->operation_key)->toEndWith(':R2');
});

it('persists the cancellation claim before asking the provider', function (): void {
    $harness = payoutLifecycleHarness('life-claim');
    [$program, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-claim');

    $executor = new InspectingPayoutExecutor(cancelConfirmed: true);
    app()->instance(RewardPayoutExecutor::class, $executor);

    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');
    expect($submitted->status)->toBe(RewardPayoutRequestStatus::Submitted);

    $cancelled = CancelRewardPayoutAction::run($submitted, 'user', $staff, 'staff', 'switch-rail');

    expect($executor->cancelStatuses)->toBe([RewardPayoutRequestStatus::Cancelling->value])
        ->and($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled)
        ->and($cancelled->evidence['cancellation']['provider_cancel_confirmed_at'] ?? null)->not->toBeNull()
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);
});

it('restores the prior status and reservation when the provider denies cancellation', function (): void {
    $harness = payoutLifecycleHarness('life-deny');
    [$program, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-deny');

    $executor = new InspectingPayoutExecutor(cancelConfirmed: true);
    app()->instance(RewardPayoutExecutor::class, $executor);

    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');
    $executor = new InspectingPayoutExecutor(cancelConfirmed: false);
    app()->instance(RewardPayoutExecutor::class, $executor);

    expect(fn () => CancelRewardPayoutAction::run($submitted, 'user', $staff, 'staff', 'try-cancel'))
        ->toThrow(InvalidArgumentException::class, 'did not confirm cancellation');

    $kept = $submitted->refresh();

    expect($kept->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($kept->evidence['cancellation']['denied_at'] ?? null)->not->toBeNull()
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])
        ->toBe((int) $submitted->amount_minor + (int) $submitted->fee_minor);

    $executor = new InspectingPayoutExecutor(cancelConfirmed: true);
    app()->instance(RewardPayoutExecutor::class, $executor);

    $cancelled = CancelRewardPayoutAction::run($kept, 'user', $staff, 'staff', 'provider-now-confirms');

    expect($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled);
});

it('classifies an unknown payout without an external id as provider-ambiguous', function (): void {
    $harness = payoutLifecycleHarness('life-unknown');
    [$program, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-unknown');

    $executor = new InspectingPayoutExecutor([
        new RewardPayoutExecution(status: 'unknown', externalPayoutId: null, externalProvider: 'inspecting'),
    ]);
    app()->instance(RewardPayoutExecutor::class, $executor);

    $unknown = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');
    expect($unknown->status)->toBe(RewardPayoutRequestStatus::Unknown)
        ->and($unknown->external_payout_id)->toBeNull();

    $executor = new InspectingPayoutExecutor(cancelConfirmed: true);
    app()->instance(RewardPayoutExecutor::class, $executor);

    $cancelled = CancelRewardPayoutAction::run($unknown, 'user', $staff, 'staff', 'provider-must-confirm');

    expect($executor->cancelStatuses)->toBe([RewardPayoutRequestStatus::Cancelling->value])
        ->and($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);
});

it('refuses external payout work inside an outer transaction before the adapter is called', function (): void {
    $harness = payoutLifecycleHarness('life-nested');
    [, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-nested');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);

    expect(fn () => DB::transaction(function () use ($request, $staff): void {
        SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');
    }))->toThrow(InvalidArgumentException::class, 'outside a database transaction');

    expect($executor->submitted)->toBe([])
        ->and($request->refresh()->status)->toBe(RewardPayoutRequestStatus::Approved);
});

it('refuses cancel, confirm, and reconcile inside an outer transaction', function (): void {
    $harness = payoutLifecycleHarness('life-nested-more');
    [, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-nested-more');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    foreach ([
        fn () => CancelRewardPayoutAction::run($submitted, 'user', $staff, 'staff', 'nested-cancel'),
        fn () => ReconcileRewardPayoutAction::run($submitted, 'user', $staff, 'staff'),
        fn () => ConfirmRewardPayoutAction::run(
            $submitted,
            ['bank_reference' => 'nested-bank'],
            'user',
            (string) Str::uuid(),
            'staff',
        ),
    ] as $operation) {
        expect(fn () => DB::transaction(fn () => $operation()))
            ->toThrow(InvalidArgumentException::class, 'outside a database transaction');
    }

    expect($submitted->refresh()->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($executor->settled)->toBe([])
        ->and($executor->cancelStatuses)->toBe([]);
});

it('keeps one operation identity through ambiguity and creates a fresh attempt after failure', function (): void {
    $harness = payoutLifecycleHarness('life-retry');
    [, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-retry');

    $first = new InspectingPayoutExecutor([
        new RewardPayoutExecution(status: 'unknown', externalPayoutId: 'op-unknown', externalProvider: 'inspecting'),
    ]);
    app()->instance(RewardPayoutExecutor::class, $first);

    $unknown = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');
    $firstReference = $first->submitted[0]->firstReference;

    $retry = new InspectingPayoutExecutor([
        new RewardPayoutExecution(status: 'pending', externalPayoutId: 'op-unknown', externalProvider: 'inspecting'),
    ]);
    app()->instance(RewardPayoutExecutor::class, $retry);

    SubmitRewardPayoutAction::run($unknown, 'user', $staff, 'staff');

    expect($retry->submitted[0]->operationKey)->toBe($first->submitted[0]->operationKey)
        ->and($retry->submitted[0]->firstReference)->toBe($firstReference);

    $failedExecutor = new InspectingPayoutExecutor(providerStatus: 'failed');
    app()->instance(RewardPayoutExecutor::class, $failedExecutor);

    $failed = ReconcileRewardPayoutAction::run($unknown->refresh(), 'user', $staff, 'staff');

    expect($failed->status)->toBe(RewardPayoutRequestStatus::Failed);

    $requeued = RequestRewardPayoutAction::run(
        (string) $harness[1]->getKey(),
        RewardPayee::query()->where('recipient_id', $harness[2])->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    $requeued = ApproveRewardPayoutAction::run($requeued, 'user', (string) Str::uuid(), 'staff', 'retry-after-failure');

    $second = new InspectingPayoutExecutor([
        new RewardPayoutExecution(status: 'pending', externalPayoutId: 'op-second', externalProvider: 'inspecting'),
    ]);
    app()->instance(RewardPayoutExecutor::class, $second);

    SubmitRewardPayoutAction::run($requeued, 'user', $staff, 'staff');

    expect($second->submitted[0]->operationKey)->toBe($first->submitted[0]->operationKey)
        ->and($second->submitted[0]->firstReference)->toBe($firstReference . '-A2')
        ->and($second->submitted[0]->firstReference)->not->toBe($firstReference);
});

it('reconciles a stuck submitting payout only after its operation lease expires', function (): void {
    $harness = payoutLifecycleHarness('life-lease');
    [, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-lease');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    $leaseExpiry = CarbonImmutable::now('UTC')->addMinutes(5);
    $evidence = $submitted->evidence ?? [];
    $evidence['submission_lease_expires_at'] = $leaseExpiry->toIso8601String();

    DB::table($submitted->getTable())->where('id', $submitted->getKey())->update([
        'status' => RewardPayoutRequestStatus::Submitting->value,
        'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
    ]);

    $reconcile = new InspectingPayoutExecutor(providerStatus: 'unknown');
    app()->instance(RewardPayoutExecutor::class, $reconcile);

    expect(fn () => ReconcileRewardPayoutAction::run($submitted->refresh(), 'user', $staff, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'operation lease');

    expect(fn () => ReconcileRewardPayoutAction::run(
        $submitted->refresh(),
        'user',
        $staff,
        'staff',
        $leaseExpiry->addMinutes(10),
    ))->toThrow(InvalidArgumentException::class, 'operation lease');

    $this->travelTo($leaseExpiry->addSecond());

    $demoted = ReconcileRewardPayoutAction::run(
        $submitted->refresh(),
        'user',
        $staff,
        'staff',
    );

    expect($demoted->status)->toBe(RewardPayoutRequestStatus::Unknown)
        ->and($demoted->evidence['reconciliation']['previous_status'] ?? null)->toBe(RewardPayoutRequestStatus::Submitting->value);

    $resubmit = new InspectingPayoutExecutor(providerStatus: 'submitted');
    app()->instance(RewardPayoutExecutor::class, $resubmit);

    $submittedAgain = SubmitRewardPayoutAction::run($demoted, 'user', $staff, 'staff');

    expect($submittedAgain->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($resubmit->submitted[0]->operationKey)->toBe($demoted->operation_key)
        ->and($resubmit->submitted[0]->firstReference)->toBe($demoted->first_reference);
});

it('keeps an expired local lease from proving the provider send absent', function (): void {
    $harness = payoutLifecycleHarness('life-nondefinite');
    [$program, $award, $memberId, $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-nondefinite');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    $evidence = $submitted->evidence ?? [];
    $evidence['submission_lease_expires_at'] = CarbonImmutable::now('UTC')->subMinute()->toIso8601String();

    DB::table($submitted->getTable())->where('id', $submitted->getKey())->update([
        'status' => RewardPayoutRequestStatus::Submitting->value,
        'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
    ]);

    $reconcile = new InspectingPayoutExecutor(providerStatus: 'provider_unreachable');
    app()->instance(RewardPayoutExecutor::class, $reconcile);

    $kept = ReconcileRewardPayoutAction::run($submitted->refresh(), 'user', $staff, 'staff');

    expect($kept->status)->toBe(RewardPayoutRequestStatus::Submitting)
        ->and($kept->evidence['last_provider_status'] ?? null)->toBe('provider_unreachable')
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])
        ->toBe((int) $request->amount_minor);

    expect(fn () => TransitionRewardAwardAction::run(
        $award->refresh(),
        RewardAwardStatus::Reversed,
        'user',
        $staff,
        'staff',
        'source-error',
    ))->toThrow(InvalidArgumentException::class, 'payout');

    $replayed = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    expect($replayed->getKey())->toBe($kept->getKey());
});

it('refuses correction reversals while the cash payout is open and converges after cancellation', function (): void {
    $harness = payoutLifecycleHarness('life-correction');
    [, $award, , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-correction');

    $sourceKey = (string) $award->source_business_key;
    $tainted = [['business_key' => $sourceKey, 'reason' => 'source-correction', 'evidence' => ['business_key' => $sourceKey]]];

    expect(fn () => TransitionRewardAwardAction::run(
        $award,
        RewardAwardStatus::Reversed,
        'user',
        $staff,
        'staff',
        'source-correction',
    ))->toThrow(InvalidArgumentException::class, 'cash payout');

    $blocked = ApplyRewardSourceCorrectionsAction::run(
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-21T00:00:00Z'),
        200,
        $tainted,
    );

    expect($blocked['reversed'])->toBe([])
        ->and($blocked['errors'][(string) $award->getKey()] ?? null)->toContain('cash payout')
        ->and($award->refresh()->status)->toBe(RewardAwardStatus::Approved);

    CancelRewardPayoutAction::run($request, 'user', $staff, 'staff', 'correction');

    $replayed = ApplyRewardSourceCorrectionsAction::run(
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-22T00:00:00Z'),
        200,
        $tainted,
    );

    expect($replayed['errors'])->toBe([])
        ->and($replayed['reversed'])->toContain((string) $award->getKey())
        ->and($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);
});

it('allocates a monotonic payout attempt after prior rows were requeued and cancelled', function (): void {
    $harness = payoutLifecycleHarness('life-attempts');
    [$program, $award, $memberId, $staff] = $harness;
    $payee = RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail();

    $first = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');
    CancelRewardPayoutAction::run($first, 'user', $staff, 'staff', 'switch');

    $second = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');
    ApproveRewardPayoutAction::run($second, 'user', (string) Str::uuid(), 'staff', 'approve');

    $executor = new InspectingPayoutExecutor(providerStatus: 'failed');
    app()->instance(RewardPayoutExecutor::class, $executor);

    $submitted = SubmitRewardPayoutAction::run($second, 'user', $staff, 'staff');
    $failed = ReconcileRewardPayoutAction::run($submitted, 'user', $staff, 'staff');

    expect($failed->status)->toBe(RewardPayoutRequestStatus::Failed)
        ->and($failed->attempt)->toBe(2);

    $requeued = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');
    ApproveRewardPayoutAction::run($requeued, 'user', (string) Str::uuid(), 'staff', 'approve-again');
    $cancelled = CancelRewardPayoutAction::run($requeued, 'user', $staff, 'staff', 'cancel-third');

    expect($requeued->refresh()->attempt)->toBe(3)
        ->and($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled);

    $replacement = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');

    expect($replacement->attempt)->toBe(4)
        ->and($replacement->operation_key)->toBe('reward-payout:' . $award->getKey() . ':R4')
        ->and($replacement->first_reference)->toBe(RequestRewardPayoutAction::firstReference((string) $award->getKey()) . '-R4')
        ->and(RewardBudgetMovement::query()
            ->where('movement_key', 'reserve:' . $award->getKey() . ':attempt:4')
            ->exists())->toBeTrue();

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe((int) $replacement->amount_minor);
});

it('keeps an expired confirmation claim confirming when the provider answer is not definitive', function (): void {
    $harness = payoutLifecycleHarness('life-confirm-indefinite');
    [, , , $staff] = $harness;
    $request = payoutLifecycleRequest($harness, 'life-confirm-indefinite');

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    $evidence = $submitted->evidence ?? [];
    $evidence['confirmation'] = [
        'token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now('UTC')->subMinute()->toIso8601String(),
        'lease_expires_at' => CarbonImmutable::now('UTC')->subMinute()->toIso8601String(),
        'actor_type' => 'user',
        'actor_id' => (string) Str::uuid(),
        'actor_role' => 'staff',
        'bank_reference' => 'indefinite-bank',
        'transfer' => ['bank_reference' => 'indefinite-bank'],
        'terms' => [],
    ];

    DB::table($submitted->getTable())->where('id', $submitted->getKey())->update([
        'status' => RewardPayoutRequestStatus::Confirming->value,
        'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
    ]);

    $reconcile = new InspectingPayoutExecutor(providerStatus: 'provider_unreachable');
    app()->instance(RewardPayoutExecutor::class, $reconcile);

    $kept = ReconcileRewardPayoutAction::run($submitted->refresh(), 'user', $staff, 'staff');

    expect($kept->status)->toBe(RewardPayoutRequestStatus::Confirming)
        ->and($kept->evidence['last_provider_status'] ?? null)->toBe('provider_unreachable');
});
