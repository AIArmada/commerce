<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Enums\RewardPayeeStatus;
use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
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
use AIArmada\Rewards\Features\Finance\Actions\RejectRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Actions\RequestRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\SubmitRewardPayoutAction;
use AIArmada\Rewards\Features\Finance\Actions\VerifyRewardPayeeAction;
use AIArmada\Rewards\Features\Finance\Api\RewardPayeeSelectionApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Finance\Queries\FundedRewardFinancialReadinessChecker;
use AIArmada\Rewards\Features\Finance\Queries\RewardPayoutInstructionMapper;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\InspectingPayoutExecutor;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use AIArmada\Rewards\Tests\Ledgers\Support\ScriptedPayoutExecutor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function payoutHarness(string $prefix): array
{
    [$program, $version] = RewardLedgerFixtures::seedVersionedProgram($prefix, RewardProgramMode::Cash);
    $program = RewardLedgerFixtures::forceActive($program);

    $memberId = (string) Str::uuid();
    $staff = RewardLedgerFixtures::staffId();
    $enrolledAt = CarbonImmutable::parse('2026-06-10T00:00:00Z');

    EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', $enrolledAt);
    RecordRewardFundingSourceAction::run('src-' . $prefix, 'MYR', 100000, 'user', $staff, 'staff');
    RecordRewardFundingAction::run((string) $program->getKey(), 'MYR', 100000, 'src-' . $prefix, 'user', $staff, 'staff');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-' . $prefix . '-1', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader))->handle(
        (string) $program->getKey(),
        RewardComponent::Cash,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-' . $prefix . '-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $award = $result->award->refresh();

    $payee = RegisterRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-' . $prefix,
        'Manual handoff',
        'user',
        $memberId,
        'member',
    );
    VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-' . $prefix,
        'Manual handoff',
        'user',
        $staff,
        'staff',
        ['verified_from_registration_id' => (string) $payee->getKey()],
    );

    (new TransitionRewardAwardAction(app(FundedRewardFinancialReadinessChecker::class), $reader))->handle(
        $award,
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'verified-ok',
        null,
        'op:' . $prefix . ':approve',
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    return [$program->refresh(), $award->refresh(), $memberId, $staff];
}

it('submits manual payouts, confirms with spend and persists replay-safe confirmation evidence', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-1');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    expect($request->status)->toBe(RewardPayoutRequestStatus::Requested)
        ->and((int) $request->fee_minor)->toBe(0);

    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'looks-good');

    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect($submitted->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($submitted->external_provider)->toBe('manual')
        ->and($submitted->external_payout_id)->toStartWith('manual:');

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe((int) $request->amount_minor);

    $confirmer = (string) Str::uuid();
    $transfer = ['bank_reference' => 'bank-audit-1', 'transferred_at' => '2026-06-17T00:00:00Z'];

    $confirmed = ConfirmRewardPayoutAction::run($request, $transfer, 'user', $confirmer, 'staff');

    $confirmation = $confirmed->evidence['confirmation'] ?? null;

    expect($confirmed->status)->toBe(RewardPayoutRequestStatus::Confirmed);
    expect((int) RewardBudgetMovement::query()->where('program_id', $program->getKey())
        ->where('kind', RewardBudgetMovementKind::Spend)->sum('amount_minor'))->toBe((int) $request->amount_minor)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);

    expect($confirmation)->toBeArray()
        ->and($confirmation['bank_reference'] ?? null)->toBe('bank-audit-1')
        ->and($confirmation['transfer'] ?? null)->toBe($transfer)
        ->and($confirmation['actor_id'] ?? null)->toBe($confirmer)
        ->and($confirmation['actor_role'] ?? null)->toBe('staff')
        ->and($confirmation['terms']['amountMinor'] ?? null)->toBe((int) $request->amount_minor)
        ->and($confirmed->confirmed_by)->toBe($confirmer);

    $replayed = ConfirmRewardPayoutAction::run($request, $transfer, 'user', $confirmer, 'staff');
    $reordered = ConfirmRewardPayoutAction::run(
        $request,
        ['transferred_at' => '2026-06-17T00:00:00Z', 'bank_reference' => 'bank-audit-1'],
        'user',
        $confirmer,
        'staff',
    );

    expect($replayed->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($reordered->status)->toBe(RewardPayoutRequestStatus::Confirmed);

    expect(fn () => ConfirmRewardPayoutAction::run(
        $request,
        ['bank_reference' => 'bank-audit-other', 'transferred_at' => '2026-06-17T00:00:00Z'],
        'user',
        $confirmer,
        'staff',
    ))->toThrow(InvalidArgumentException::class, 'does not match');

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['net_spent'])->toBe((int) $request->amount_minor);
});

it('refuses a payout request replay with changed frozen fee responsibility', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-replay-terms');
    $awardId = (string) $award->getKey();
    $payee = RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail();

    $first = RequestRewardPayoutAction::run($awardId, $payee, 'manual', 'program', 'user', $staff, 'staff');
    $replay = RequestRewardPayoutAction::run($awardId, $payee, 'manual', 'program', 'user', $staff, 'staff');

    expect($replay->getKey())->toBe($first->getKey());

    expect(fn () => RequestRewardPayoutAction::run($awardId, $payee, 'manual', 'recipient', 'user', $staff, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'different frozen terms');

    expect(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe((int) $first->amount_minor);
});

it('cancels requested payouts directly with release', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-2');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    $cancelled = CancelRewardPayoutAction::run($request, 'user', $staff, 'staff', 'recipient-asked');

    expect($cancelled->status)->toBe(RewardPayoutRequestStatus::Cancelled)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe(0);
});

it('reconciles submitted manual payouts as evidence-only', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-3');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');
    SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    $reconciled = ReconcileRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect($reconciled->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($reconciled->evidence['last_reconciled_at'] ?? null)->not->toBeNull()
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe((int) $request->amount_minor);
});

it('maps executor outcomes honestly without duplicating money', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-4');

    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'completed', externalPayoutId: 'op-1', externalProvider: 'scripted', externalReference: 'REF-1'),
    ]));

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');

    $confirmed = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect($confirmed->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($confirmed->provider_reference)->toBe('REF-1')
        ->and((int) RewardBudgetMovement::query()->where('program_id', $program->getKey())
            ->where('kind', RewardBudgetMovementKind::Spend)->sum('amount_minor'))->toBe((int) $request->amount_minor);

    expect(fn () => SubmitRewardPayoutAction::run($request->refresh(), 'user', $staff, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'approved');
});

it('refuses payee registration and verification for unconfigured methods', function (): void {
    config()->set('rewards.payouts.methods', ['manual']);

    $memberId = (string) Str::uuid();
    $staff = (string) Str::uuid();

    expect(fn () => RegisterRewardPayeeAction::run(
        'user',
        $memberId,
        'paypal',
        'member@example.test',
        'Member PayPal',
        'user',
        $memberId,
        'member',
    ))->toThrow(InvalidArgumentException::class, 'Payout method [paypal] is not configured.');

    expect(fn () => VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'paypal',
        'member@example.test',
        'Member PayPal',
        'user',
        $staff,
        'staff',
    ))->toThrow(InvalidArgumentException::class, 'Payout method [paypal] is not configured.');

    expect(RewardPayee::query()->count())->toBe(0);
});

it('refuses recipient-owned payout submission and cancellation', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-own-1');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    expect(fn () => SubmitRewardPayoutAction::run($request, 'user', $memberId, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'Recipient-owned payout submission is prohibited.');

    expect(fn () => CancelRewardPayoutAction::run($request, 'user', $memberId, 'staff', 'changed-mind'))
        ->toThrow(InvalidArgumentException::class, 'Recipient-owned payout cancellation is prohibited.');

    expect($request->refresh()->status)->toBe(RewardPayoutRequestStatus::Requested);
});

it('refuses stale or mismatched payee registrations without replacing the current destination', function (): void {
    $memberId = (string) Str::uuid();
    $staff = RewardLedgerFixtures::staffId();

    $verified = VerifyRewardPayeeAction::run('user', $memberId, 'manual', 'acct-live', 'Live destination', 'user', $staff, 'staff');
    $old = RegisterRewardPayeeAction::run('user', $memberId, 'manual', 'acct-old', 'Old registration', 'user', $memberId, 'member');
    $current = RegisterRewardPayeeAction::run('user', $memberId, 'manual', 'acct-new', 'Current registration', 'user', $memberId, 'member');

    expect(fn () => VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-old',
        'Old registration',
        'user',
        $staff,
        'staff',
        ['verified_from_registration_id' => (string) $old->getKey()],
    ))->toThrow(InvalidArgumentException::class, 'matching current pending registration');

    expect(fn () => VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-old',
        'Old registration',
        'user',
        $staff,
        'staff',
        ['verified_from_registration_id' => (string) $current->getKey()],
    ))->toThrow(InvalidArgumentException::class, 'matching current pending registration');

    expect($verified->refresh()->status)->toBe(RewardPayeeStatus::Verified)
        ->and($old->refresh()->status)->toBe(RewardPayeeStatus::Superseded)
        ->and($current->refresh()->status)->toBe(RewardPayeeStatus::Pending)
        ->and(RewardPayee::query()->where('recipient_id', $memberId)->count())->toBe(3);

    $replacement = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-new',
        'Current registration',
        'user',
        $staff,
        'staff',
        ['verified_from_registration_id' => (string) $current->getKey()],
    );

    expect($replacement->status)->toBe(RewardPayeeStatus::Verified)
        ->and($verified->refresh()->status)->toBe(RewardPayeeStatus::Superseded)
        ->and($current->refresh()->status)->toBe(RewardPayeeStatus::Superseded);

    expect(fn () => VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-new',
        'Current registration',
        'user',
        $staff,
        'staff',
        ['verified_from_registration_id' => (string) $current->getKey()],
    ))->toThrow(InvalidArgumentException::class, 'matching current pending registration');

    expect($replacement->refresh()->status)->toBe(RewardPayeeStatus::Verified)
        ->and(RewardPayee::query()->where('recipient_id', $memberId)->count())->toBe(4);
});

it('selects only verified payees belonging to the scoped award recipient', function (): void {
    [, $award, $memberId, $staff] = payoutHarness('pay-select');
    $awardId = (string) $award->getKey();
    $verified = RewardPayee::query()->where('recipient_id', $memberId)->where('status', RewardPayeeStatus::Verified)->firstOrFail();
    $pending = RewardPayee::factory()->create(['recipient_id' => $memberId]);
    $foreign = RewardPayee::factory()->create([
        'recipient_id' => (string) Str::uuid(),
        'status' => RewardPayeeStatus::Verified,
        'verified_at' => now(),
        'verified_by' => $staff,
    ]);

    $selection = app(RewardPayeeSelectionApi::class);

    expect($selection->optionsForAward($awardId))->toBe([(string) $verified->getKey() => 'manual — Manual handoff'])
        ->and($selection->methodForAward($awardId, (string) $verified->getKey()))->toBe('manual')
        ->and($selection->methodForAward($awardId, (string) $pending->getKey()))->toBeNull()
        ->and($selection->methodForAward($awardId, (string) $foreign->getKey()))->toBeNull()
        ->and($selection->optionsForAward((string) Str::uuid()))->toBe([]);
});

it('replaces a safely cancelled payout attempt with a new immutable attempt', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-replace');

    $payee = RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail();

    $first = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');
    $cancelled = CancelRewardPayoutAction::run($first, 'user', $staff, 'staff', 'switch-payee');

    $replacementPayee = VerifyRewardPayeeAction::run(
        'user',
        $memberId,
        'manual',
        'acct-replacement',
        'Replacement handoff',
        'user',
        $staff,
        'staff',
    );

    $second = RequestRewardPayoutAction::run((string) $award->getKey(), $replacementPayee, 'manual', 'program', 'user', $staff, 'staff');

    expect($second->getKey())->not->toBe($cancelled->getKey())
        ->and($second->status)->toBe(RewardPayoutRequestStatus::Requested)
        ->and($second->operation_key)->toBe('reward-payout:' . $award->getKey() . ':R2')
        ->and($second->first_reference)->toBe(RequestRewardPayoutAction::firstReference((string) $award->getKey()) . '-R2')
        ->and($cancelled->refresh()->status)->toBe(RewardPayoutRequestStatus::Cancelled)
        ->and($cancelled->binding_key)->toBeNull()
        ->and($second->binding_key)->toBe('award:' . $award->getKey());
});

it('prioritizes the active award binding over cancelled history at a tied timestamp', function (): void {
    $program = RewardProgram::factory()->create();
    $award = RewardAward::factory()->create([
        'program_id' => $program->getKey(),
        'component' => RewardComponent::Cash,
        'status' => RewardAwardStatus::Approved,
        'amount_snapshot' => ['type' => 'cash', 'minor_units' => 100, 'currency' => 'MYR'],
    ]);

    $active = RewardPayoutRequest::factory()->create([
        'award_id' => $award->getKey(),
        'binding_key' => 'award:' . $award->getKey(),
        'program_id' => $program->getKey(),
        'operation_key' => 'reward-payout:' . $award->getKey(),
        'status' => RewardPayoutRequestStatus::Requested,
    ]);

    $cancelled = RewardPayoutRequest::factory()->create([
        'award_id' => $award->getKey(),
        'binding_key' => null,
        'program_id' => $program->getKey(),
        'operation_key' => 'reward-payout:' . $award->getKey() . ':R2',
        'first_reference' => 'RWP-CANCELLED-HISTORY',
        'status' => RewardPayoutRequestStatus::Cancelled,
        'cancelled_at' => now('UTC'),
    ]);

    DB::table($cancelled->getTable())->where('id', $cancelled->getKey())->update([
        'created_at' => $active->created_at,
    ]);

    $snapshot = app(RewardPayoutQueryApi::class)->forAward((string) $award->getKey());

    expect($snapshot?->id)->toBe((string) $active->getKey());
});

it('recovers a confirmation with the frozen instruction instead of mutable current terms', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-confirm-recovery');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    $confirmer = (string) Str::uuid();
    $transfer = ['bank_reference' => 'bank-recovery-1', 'transferred_at' => '2026-06-17T00:00:00Z'];
    $terms = RewardPayoutInstructionMapper::fromRequest($submitted)->toSnapshot();

    $evidence = $submitted->evidence ?? [];
    $evidence['confirmation'] = [
        'token' => (string) Str::uuid(),
        'started_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        'lease_expires_at' => CarbonImmutable::now('UTC')->addMinutes(5)->toIso8601String(),
        'actor_type' => 'user',
        'actor_id' => $confirmer,
        'actor_role' => 'staff',
        'bank_reference' => 'bank-recovery-1',
        'transfer' => $transfer,
        'terms' => $terms,
    ];
    $evidence['submission_reference'] = 'tampered-current-reference';

    $submitted->forceFill([
        'status' => RewardPayoutRequestStatus::Confirming,
        'evidence' => $evidence,
    ])->save();

    $executor = new InspectingPayoutExecutor;
    app()->instance(RewardPayoutExecutor::class, $executor);

    $confirmed = ConfirmRewardPayoutAction::run($submitted->refresh(), $transfer, 'user', $confirmer, 'staff');

    expect($confirmed->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($executor->settledInstructions)->toHaveCount(1)
        ->and($executor->settledInstructions[0]->firstReference)->toBe($terms['firstReference'])
        ->and($executor->settledInstructions[0]->firstReference)->not->toBe('tampered-current-reference')
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['net_spent'])->toBe((int) $request->amount_minor);
});

it('never submits a payout without persisting its durable submission attempt', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-core-veto');

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );

    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');

    RewardPayoutRequest::saving(static fn (RewardPayoutRequest $row): bool => $row->status !== RewardPayoutRequestStatus::Submitting);
    $executor = Mockery::mock(RewardPayoutExecutor::class);
    $executor->shouldNotReceive('submit');
    app()->instance(RewardPayoutExecutor::class, $executor);

    expect(fn () => SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff'))
        ->toThrow(RuntimeException::class, 'Reward payout persistence was cancelled.')
        ->and($request->fresh()->status)->toBe(RewardPayoutRequestStatus::Approved)
        ->and(RewardBudgetLedger::balances((string) $program->getKey(), 'MYR')['reserved'])->toBe((int) $request->amount_minor);
});

it('rolls back payee replacement and rejects cancelled lifecycle writes', function (): void {
    $member = (string) Str::uuid();
    $staff = RewardLedgerFixtures::staffId();
    $pending = RegisterRewardPayeeAction::run('user', $member, 'manual', 'original', 'Original account', 'user', $member, 'member');

    RewardPayee::saving(static fn (RewardPayee $row): ?bool => $row->account_ref === 'cancelled' || $row->status === RewardPayeeStatus::Rejected ? false : null);

    try {
        expect(fn () => RegisterRewardPayeeAction::run('user', $member, 'manual', 'cancelled', 'Cancelled account', 'user', $member, 'member'))
            ->toThrow(RuntimeException::class, 'Payee registration was cancelled.')
            ->and(fn () => VerifyRewardPayeeAction::run('user', $member, 'manual', 'cancelled', 'Cancelled account', 'user', $staff, 'staff'))
            ->toThrow(RuntimeException::class, 'Payee verification was cancelled.')
            ->and(fn () => RejectRewardPayeeAction::run($pending, 'user', $staff, 'staff', 'Rejected'))
            ->toThrow(RuntimeException::class, 'Payee rejection was cancelled.');

        expect($pending->fresh()->status)->toBe(RewardPayeeStatus::Pending)
            ->and(RewardPayee::query()->where('recipient_id', $member)->count())->toBe(1);
    } finally {
        RewardPayee::flushEventListeners();
        RewardPayee::clearBootedModels();
    }
});

it('clears all prior external payout identities when requeueing a failed attempt', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-requeue-refs');
    $payee = RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail();

    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'failed', externalPayoutId: 'op-fail', externalReferenceId: 'ref-fail', externalProvider: 'rail-one', externalReference: 'FAIL-REF', failureCode: 'DECLINED'),
    ]));

    $request = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');
    $failed = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect($failed->status)->toBe(RewardPayoutRequestStatus::Failed)
        ->and($failed->external_reference_id)->toBe('ref-fail')
        ->and($failed->external_provider)->toBe('rail-one');

    $requeued = RequestRewardPayoutAction::run((string) $award->getKey(), $payee, 'manual', 'program', 'user', $staff, 'staff');

    expect($requeued->attempt)->toBe(2)
        ->and($requeued->external_payout_id)->toBeNull()
        ->and($requeued->external_reference_id)->toBeNull()
        ->and($requeued->external_provider)->toBeNull()
        ->and($requeued->evidence['prior_payouts'][0]['id'] ?? null)->toBe('op-fail')
        ->and($requeued->evidence['prior_payouts'][0]['reference_id'] ?? null)->toBe('ref-fail')
        ->and($requeued->evidence['prior_payouts'][0]['provider'] ?? null)->toBe('rail-one');

    ApproveRewardPayoutAction::run($requeued, 'user', (string) Str::uuid(), 'staff', 'retry');
    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'pending', externalPayoutId: 'op-second', externalReferenceId: 'ref-second', externalProvider: 'rail-two', externalReference: 'SECOND-REF'),
    ]));

    $submitted = SubmitRewardPayoutAction::run($requeued, 'user', $staff, 'staff');

    expect($submitted->status)->toBe(RewardPayoutRequestStatus::Submitted)
        ->and($submitted->external_payout_id)->toBe('op-second')
        ->and($submitted->external_reference_id)->toBe('ref-second')
        ->and($submitted->external_provider)->toBe('rail-two');
});

it('refuses recipient-owned payout reconciliation', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-own-reconcile');
    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');
    $submitted = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect(fn () => ReconcileRewardPayoutAction::run($submitted, 'user', $memberId, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'Recipient-owned payout reconciliation is prohibited.')
        ->and($submitted->refresh()->status)->toBe(RewardPayoutRequestStatus::Submitted);
});

it('returns an auto-confirmed payout on matching confirmation retry', function (): void {
    [$program, $award, $memberId, $staff] = payoutHarness('pay-auto-confirm');

    app()->bind(RewardPayoutExecutor::class, fn (): RewardPayoutExecutor => new ScriptedPayoutExecutor([
        new RewardPayoutExecution(status: 'completed', externalPayoutId: 'op-auto', externalProvider: 'scripted', externalReference: 'AUTO-REF'),
    ]));

    $request = RequestRewardPayoutAction::run(
        (string) $award->getKey(),
        RewardPayee::query()->where('recipient_id', $memberId)->where('status', 'verified')->firstOrFail(),
        'manual',
        'program',
        'user',
        $staff,
        'staff',
    );
    ApproveRewardPayoutAction::run($request, 'user', (string) Str::uuid(), 'staff', 'ok');
    $confirmed = SubmitRewardPayoutAction::run($request, 'user', $staff, 'staff');

    expect($confirmed->status)->toBe(RewardPayoutRequestStatus::Confirmed)
        ->and($confirmed->evidence['confirmation'] ?? null)->toBeNull();

    $confirmer = (string) Str::uuid();
    $replay = ConfirmRewardPayoutAction::run($confirmed, ['bank_reference' => 'AUTO-REF'], 'user', $confirmer, 'staff');

    expect($replay->status)->toBe(RewardPayoutRequestStatus::Confirmed);

    expect(fn () => ConfirmRewardPayoutAction::run($confirmed, ['bank_reference' => 'OTHER-REF'], 'user', $confirmer, 'staff'))
        ->toThrow(InvalidArgumentException::class, 'does not match the recorded provider reference');
});
