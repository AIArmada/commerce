<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardPreviewDecision;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardSourceCorrectionStatus;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardEvaluationOutcome;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Enrollment\Actions\LeaveRewardProgramAction;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\PreviewRewardQualificationAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceComponentClaim;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Programs\Actions\PublishRewardProgramVersionAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function ledgerHarness(string $prefix = 'ledger-eval', array $ruleOverrides = []): array
{
    return RewardLedgerFixtures::seedActiveEnrolled($prefix, RewardProgramMode::Points, $ruleOverrides);
}

it('awards a clean fact with frozen snapshots, entry, claim, and caps', function (): void {
    [$program, $version, , $memberId] = ledgerHarness();

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-clean-1', $memberId));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-clean-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($result->duplicate)->toBeFalse()
        ->and($result->award->status)->toBe(RewardAwardStatus::Approved)
        ->and($result->award->approved_at)->not->toBeNull()
        ->and($result->award->amount_snapshot)->toEqual(['type' => 'points', 'points' => 10, 'unit' => 'pts'])
        ->and($result->award->policy_snapshot['policy_version'])->toBe(1)
        ->and($result->award->policy_snapshot['material_terms_hash'])->toBe((string) $version->material_terms_hash)
        ->and($result->award->consent_snapshot['acceptance_id'])->not->toBeEmpty()
        ->and($result->award->source_snapshot['source_business_key'])->toBe('src-clean-1')
        ->and($result->award->entries()->count())->toBe(1)
        ->and(RewardSourceComponentClaim::query()->count())->toBe(1)
        ->and($reader->readCount('src-clean-1'))->toBeGreaterThanOrEqual(2);
});

it('freezes the matching per-outcome amount and refuses a first-only repeat', function (): void {
    config(['rewards.outcomes' => ['signup', 'attendance']]);

    $variants = [
        [
            'outcomes' => ['signup'],
            'roles' => [RewardBeneficiaryRole::Sharer->value],
            'min_verification' => RewardVerificationLevel::Accepted->value,
            'first_only' => true,
            'points' => 5,
            'unit' => 'pts',
        ],
        [
            'outcomes' => ['attendance'],
            'roles' => [RewardBeneficiaryRole::Sharer->value],
            'min_verification' => RewardVerificationLevel::StaffVerified->value,
            'first_only' => false,
            'points' => 15,
            'unit' => 'pts',
        ],
    ];
    [$program, , , $memberId] = ledgerHarness('ledger-outcome-amounts', [
        'components' => [[
            'type' => 'points',
            'variants' => $variants,
        ]],
        'eligibility' => [
            'outcomes' => ['signup', 'attendance'],
            'min_verification' => RewardVerificationLevel::Accepted->value,
            'first_only' => false,
        ],
    ]);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-outcome-signup', $memberId, outcome: 'signup', overrides: [
        'verification' => RewardVerificationLevel::Accepted,
    ]));
    $reader->seed(RewardLedgerFixtures::fact('src-outcome-attendance', $memberId, outcome: 'attendance'));
    $reader->seed(RewardLedgerFixtures::fact('src-outcome-repeat', $memberId, outcome: 'signup', overrides: [
        'verification' => RewardVerificationLevel::Accepted,
        'isFirstTime' => false,
    ]));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $decision = CarbonImmutable::parse('2026-06-15T00:00:00Z');
    $signup = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Sharer, 'src-outcome-signup', $decision);
    $attendance = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Sharer, 'src-outcome-attendance', $decision);
    $repeat = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Sharer, 'src-outcome-repeat', $decision);

    expect($signup->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($signup->award->amount_snapshot['points'])->toBe(5)
        ->and($attendance->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($attendance->award->amount_snapshot['points'])->toBe(15)
        ->and($repeat->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and($repeat->reasons)->toBe(['recurring_excluded']);
});

it('lets a matching activity variant loosen program eligibility and keeps preview in parity', function (): void {
    config(['rewards.outcomes' => ['signup', 'attendance']]);

    $roles = [RewardBeneficiaryRole::Sharer->value];
    [$program, , , $memberId] = ledgerHarness('ledger-variant-loosen', [
        'components' => [[
            'type' => 'points',
            'variants' => [[
                'outcomes' => ['attendance'],
                'roles' => $roles,
                'min_verification' => RewardVerificationLevel::Accepted->value,
                'first_only' => false,
                'points' => 23,
                'unit' => 'pts',
            ]],
        ]],
        'eligibility' => [
            'outcomes' => ['attendance'],
            'min_verification' => RewardVerificationLevel::StaffVerified->value,
            'first_only' => true,
        ],
    ]);

    $fact = RewardLedgerFixtures::fact('src-variant-loosen-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'verification' => RewardVerificationLevel::Accepted,
        'isFirstTime' => false,
    ]);
    $reader = new FakeRewardSourceFactReader;
    $reader->seed($fact);

    $live = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Sharer,
        $fact->sourceBusinessKey,
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );
    $preview = PreviewRewardQualificationAction::run(
        (string) $program->getKey(),
        RewardComponent::Points,
        [
            'source_business_key' => $fact->sourceBusinessKey,
            'outcome' => $fact->outcome,
            'category' => $fact->category,
            'occurred_at' => $fact->occurredAt->toIso8601String(),
            'verification' => $fact->verification->value,
            'is_first_time' => $fact->isFirstTime,
            'actor_id' => $fact->actorId,
            'sharer_id' => $fact->sharerId,
            'is_claimed_identity' => $fact->isClaimedIdentity,
            'is_attributed' => $fact->isAttributed,
            'beneficiary_role' => RewardBeneficiaryRole::Sharer->value,
        ],
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ['member_type' => 'user', 'member_id' => $memberId],
    );

    expect($live->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($live->award->amount_snapshot['points'])->toBe(23)
        ->and($live->award->policy_snapshot['components'][0]['min_verification'])->toBe('accepted')
        ->and($live->award->policy_snapshot['components'][0]['first_only'])->toBeFalse()
        ->and($preview->decision)->toBe(RewardPreviewDecision::Eligible);
});

it('keeps tightened activity variants blocking weaker recurring evidence', function (): void {
    config(['rewards.outcomes' => ['signup', 'attendance']]);

    [$program, , , $memberId] = ledgerHarness('ledger-variant-tighten', [
        'components' => [[
            'type' => 'points',
            'variants' => [[
                'outcomes' => ['attendance'],
                'roles' => [RewardBeneficiaryRole::Sharer->value],
                'min_verification' => RewardVerificationLevel::StaffVerified->value,
                'first_only' => true,
                'points' => 23,
                'unit' => 'pts',
            ]],
        ]],
        'eligibility' => [
            'outcomes' => ['attendance'],
            'min_verification' => RewardVerificationLevel::Accepted->value,
            'first_only' => false,
        ],
    ]);
    $fact = RewardLedgerFixtures::fact('src-variant-tighten-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'verification' => RewardVerificationLevel::Accepted,
        'isFirstTime' => false,
    ]);
    $reader = new FakeRewardSourceFactReader;
    $reader->seed($fact);

    $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Sharer,
        $fact->sourceBusinessKey,
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and($result->reasons)->toContain('verification_insufficient')
        ->and($result->award->policy_snapshot['components'][0]['min_verification'])->toBe('staff_verified')
        ->and($result->award->policy_snapshot['components'][0]['first_only'])->toBeTrue();
});

it('returns the frozen first award on duplicate evaluation and version switch', function (): void {
    [$program, $v1, , $memberId] = ledgerHarness('ledger-dup');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-dup-1', $memberId));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $decision = CarbonImmutable::parse('2026-06-15T00:00:00Z');

    $first = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-dup-1', $decision);
    $second = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-dup-1', $decision);

    expect($second->duplicate)->toBeTrue()
        ->and((string) $second->award->getKey())->toBe((string) $first->award->getKey())
        ->and(RewardAward::query()->count())->toBe(1);

    $rules = RewardLedgerFixtures::rules();
    $rules['components'] = [['type' => 'points', 'points' => 50, 'unit' => 'pts']];
    $terms = RewardLedgerFixtures::terms();
    $terms['version_label'] = 'draft-2';
    $effective = CarbonImmutable::parse('2026-07-01T00:00:00Z');
    $v2 = PublishRewardProgramVersionAction::run($program, $effective, $rules, $terms, 'raise', null, null, $effective);

    EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $v2->getKey(), 'member-portal', CarbonImmutable::parse('2026-07-02T00:00:00Z'));

    $third = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-dup-1', CarbonImmutable::parse('2026-07-05T00:00:00Z'));

    expect($third->duplicate)->toBeTrue()
        ->and((string) $third->award->getKey())->toBe((string) $first->award->getKey())
        ->and($third->award->amount_snapshot['points'])->toBe(10)
        ->and($third->award->policy_snapshot['policy_version'])->toBe(1)
        ->and(RewardAward::query()->count())->toBe(1);
});

it('refuses unknown sources without writing rows', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-unk');

    $action = new EvaluateRewardEntitlementAction(new FakeRewardSourceFactReader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-missing', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'unknown_source');

    expect(RewardAward::query()->count())->toBe(0);

    $defaultAction = app(EvaluateRewardEntitlementAction::class);

    expect(fn () => $defaultAction->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-missing', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'unknown_source');

    expect(RewardAward::query()->count())->toBe(0);
});

it('records permanent rejections for merits failures', function (array $factOverrides, string $reason): void {
    [$program, , , $memberId] = ledgerHarness('ledger-rej');

    if (($factOverrides['sharerId'] ?? null) === '@recipient') {
        $factOverrides['sharerId'] = $memberId;
    }

    if (($factOverrides['actorId'] ?? null) === '@recipient') {
        $factOverrides['actorId'] = $memberId;
    }

    $source = 'src-rej-' . Str::lower(Str::random(6));
    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($source, $memberId, '2026-06-12T00:00:00Z', 'attendance', $factOverrides));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, $factOverrides['@role'] ?? RewardBeneficiaryRole::Recipient, $source, CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and($result->reasons)->toBe([$reason])
        ->and($result->award->status)->toBe(RewardAwardStatus::Rejected)
        ->and($result->award->rejected_at)->not->toBeNull()
        ->and($result->award->entries()->count())->toBe(1);

    $retry = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, $factOverrides['@role'] ?? RewardBeneficiaryRole::Recipient, $source, CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($retry->duplicate)->toBeTrue()
        ->and(RewardAward::query()->count())->toBe(1);
})->with([
    'self credit' => [['actorId' => '@recipient', 'sharerId' => '@recipient'], 'self_credit_excluded'],
    'bot' => [['isBot' => true], 'source_bot_excluded'],
    'invalid' => [['isValid' => false], 'source_invalid'],
    'cancelled' => [['isCancelled' => true], 'source_cancelled'],
    'unattributed' => [['isAttributed' => false], 'late_attribution_refused'],
    'weak verification' => [['verification' => RewardVerificationLevel::Unverified], 'verification_insufficient'],
    'outcome not allowlisted' => [['outcome' => 'saved_item'], 'outcome_not_allowlisted'],
    'fraud confirmed' => [['fraudStatus' => RewardSourceFraudStatus::Confirmed], 'fraud_confirmed'],
    'withdrawn' => [['correctionStatus' => RewardSourceCorrectionStatus::Withdrawn], 'source_withdrawn'],
    'beneficiary mismatch' => [['sharerId' => (string) Str::uuid()], 'beneficiary_mismatch'],
]);

it('awards an unattributed fact to an actor-bound role without freezing a rejection', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-actor-unattr');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-actor-unattr-1', (string) Str::uuid(), '2026-06-12T00:00:00Z', 'attendance', [
        'actorId' => $memberId,
        'isAttributed' => false,
    ]));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Participant,
        'src-actor-unattr-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($result->award->status)->toBe(RewardAwardStatus::Approved)
        ->and($result->award->beneficiary_role)->toBe(RewardBeneficiaryRole::Participant)
        ->and(RewardAward::query()->where('source_business_key', 'src-actor-unattr-1')->count())->toBe(1)
        ->and(RewardAward::query()->where('source_business_key', 'src-actor-unattr-1')->where('status', RewardAwardStatus::Rejected->value)->count())->toBe(0);
});

it('refuses not-yet-authorized attempts without freezing rows', function (): void {
    [$program, $version, $enrollment, $memberId] = ledgerHarness('ledger-trans');

    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Paused);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-paused-1', $memberId));
    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-paused-1', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'program_not_active');

    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    $ok = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-paused-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($ok->outcome)->toBe(RewardEvaluationOutcome::Awarded);

    LeaveRewardProgramAction::run($enrollment, 'left-test', CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    $reader->seed(RewardLedgerFixtures::fact('src-left-1', $memberId));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-left-1', CarbonImmutable::parse('2026-06-17T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'enrollment_left');

    expect(RewardAward::query()->where('source_business_key', 'src-left-1')->count())->toBe(0);
});

it('refuses stale consent, guest claims, and evidence after the decision transiently', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-stale');

    $rules = RewardLedgerFixtures::rules();
    $rules['components'] = [['type' => 'points', 'points' => 20, 'unit' => 'pts']];
    $terms = RewardLedgerFixtures::terms();
    $terms['version_label'] = 'draft-2';
    $effective = CarbonImmutable::parse('2026-07-01T00:00:00Z');
    PublishRewardProgramVersionAction::run($program, $effective, $rules, $terms, 'raise', null, null, $effective);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-stale-1', $memberId, '2026-07-02T00:00:00Z'));
    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-stale-1', CarbonImmutable::parse('2026-07-05T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'acceptance_stale_material_change');

    expect(RewardAward::query()->where('source_business_key', 'src-stale-1')->count())->toBe(0);

    $reader->seed(RewardLedgerFixtures::fact('src-guest-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isClaimedIdentity' => false]));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-guest-1', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'guest_unclaimed');

    $reader->seed(RewardLedgerFixtures::fact('src-future-1', $memberId, '2026-06-20T00:00:00Z'));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-future-1', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'evidence_after_decision');

    expect(RewardAward::query()->count())->toBe(0);
});

it('holds fraud suspects, ambiguous devices, and policy holds instead of approving', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-hold');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-suspect-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['fraudStatus' => RewardSourceFraudStatus::Suspect]));
    $reader->seed(RewardLedgerFixtures::fact('src-ambig-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    $suspect = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-suspect-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));
    $ambiguous = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-ambig-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($suspect->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($suspect->reasons)->toBe(['fraud_suspect_held'])
        ->and($suspect->award->status)->toBe(RewardAwardStatus::Held)
        ->and($ambiguous->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($ambiguous->reasons)->toBe(['hold_required']);
});

it('records cash candidates as held prerequisites, never approved money', function (): void {
    [$program] = RewardLedgerFixtures::seedVersionedProgram('ledger-cash', RewardProgramMode::Cash, [
        'components' => [[
            'type' => 'cash',
            'variants' => [[
                'outcomes' => ['attendance'],
                'roles' => [RewardBeneficiaryRole::Recipient->value],
                'min_verification' => RewardVerificationLevel::StaffVerified->value,
                'first_only' => false,
                'minor_units' => 250,
                'currency' => 'USD',
            ]],
        ]],
        'eligibility' => ['outcomes' => ['attendance']],
    ]);
    $program = RewardLedgerFixtures::forceActive($program);

    $memberId = (string) Str::uuid();
    $version = $program->versions()->orderBy('version')->firstOrFail();
    EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-cash-1', $memberId));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle((string) $program->getKey(), RewardComponent::Cash, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-cash-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($result->reasons)->toBe(['financial_readiness_pending'])
        ->and($result->award->amount_snapshot)->toEqual([
            'type' => 'cash',
            'outcomes' => ['attendance'],
            'roles' => [RewardBeneficiaryRole::Recipient->value],
            'min_verification' => 'staff_verified',
            'first_only' => false,
            'minor_units' => 250,
            'currency' => 'USD',
        ])
        ->and($result->award->policy_snapshot['components'])->toEqual([$result->award->amount_snapshot])
        ->and($result->award->status)->toBe(RewardAwardStatus::Held);
});

it('freezes a selected points variant in the held policy snapshot', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-held-variant-points', [
        'components' => [[
            'type' => 'points',
            'variants' => [[
                'outcomes' => ['attendance'],
                'roles' => [RewardBeneficiaryRole::Recipient->value],
                'min_verification' => RewardVerificationLevel::Accepted->value,
                'first_only' => false,
                'points' => 41,
                'unit' => 'pts',
            ]],
        ]],
        'eligibility' => ['outcomes' => ['attendance']],
        'holds' => ['manual_review_outcomes' => ['attendance']],
    ]);
    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-held-variant-points', $memberId));

    $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-held-variant-points',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($result->award->amount_snapshot['points'])->toBe(41)
        ->and($result->award->policy_snapshot['components'])->toEqual([$result->award->amount_snapshot])
        ->and($result->award->policy_snapshot['components'][0]['roles'])->toBe([RewardBeneficiaryRole::Recipient->value]);
});

it('records benefit candidates as held prerequisites with exact amount snapshots', function (): void {
    [$program] = RewardLedgerFixtures::seedVersionedProgram('ledger-benefit', RewardProgramMode::Benefit);
    $program = RewardLedgerFixtures::forceActive($program);

    $memberId = (string) Str::uuid();
    $version = $program->versions()->orderBy('version')->firstOrFail();
    EnrollRewardMemberAction::run((string) $program->getKey(), 'user', $memberId, (string) $version->getKey(), 'member-portal', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-benefit-1', $memberId));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle((string) $program->getKey(), RewardComponent::Benefit, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-benefit-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Held)
        ->and($result->reasons)->toBe(['financial_readiness_pending'])
        ->and($result->award->amount_snapshot['type'])->toBe('benefit')
        ->and($result->award->amount_snapshot['benefit_key'])->toBe('welcome-credit')
        ->and($result->award->fulfilled_at)->toBeNull();
});

it('proceeds on corrected sources while freezing the correction evidence', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-corr');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-corr-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'correctionStatus' => RewardSourceCorrectionStatus::Corrected,
        'correctionId' => 'corr-42',
    ]));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $result = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-corr-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($result->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($result->award->source_snapshot['correction_status'])->toBe('corrected')
        ->and($result->award->source_snapshot['correction_id'])->toBe('corr-42');
});

it('qualifies preclaim facts inside the published lookback and rejects outside', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-look');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-pre-in-1', $memberId, '2026-05-20T00:00:00Z'));
    $reader->seed(RewardLedgerFixtures::fact('src-pre-out-1', $memberId, '2026-04-01T00:00:00Z'));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    $inside = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-pre-in-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));
    $outside = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-pre-out-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($inside->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($outside->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and($outside->reasons)->toBe(['outside_preclaim_lookback']);
});

it('aborts when the source fact changes mid-evaluation and succeeds on retry', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-chg');

    $first = RewardLedgerFixtures::fact('src-chg-1', $memberId);
    $changed = RewardLedgerFixtures::fact('src-chg-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isBot' => true]);

    $reader = new FakeRewardSourceFactReader(['src-chg-1' => [$first, $changed]]);
    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    expect(fn () => $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-chg-1', CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Source fact changed');

    expect(RewardAward::query()->count())->toBe(0);

    $steady = new FakeRewardSourceFactReader;
    $steady->seed($first);
    $retry = (new EvaluateRewardEntitlementAction($steady, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Recipient, 'src-chg-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($retry->outcome)->toBe(RewardEvaluationOutcome::Awarded);
});

it('binds participant and staff roles to actor identities', function (): void {
    [$program, , , $memberId] = ledgerHarness('ledger-roles');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-part-1', (string) Str::uuid(), '2026-06-12T00:00:00Z', 'attendance', ['actorId' => $memberId]));
    $reader->seed(RewardLedgerFixtures::fact('src-staff-1', (string) Str::uuid(), '2026-06-12T00:00:00Z', 'attendance', ['actorId' => $memberId, 'actorRole' => RewardBeneficiaryRole::Staff]));

    $action = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    $participant = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Participant, 'src-part-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));
    $staff = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Staff, 'src-staff-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($participant->outcome)->toBe(RewardEvaluationOutcome::Awarded)
        ->and($staff->outcome)->toBe(RewardEvaluationOutcome::Awarded);

    $reader->seed(RewardLedgerFixtures::fact('src-part-bad-1', (string) Str::uuid(), '2026-06-12T00:00:00Z', 'attendance', ['actorId' => (string) Str::uuid()]));

    $mismatch = $action->handle((string) $program->getKey(), RewardComponent::Points, 'user', $memberId, RewardBeneficiaryRole::Participant, 'src-part-bad-1', CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect($mismatch->outcome)->toBe(RewardEvaluationOutcome::Rejected)
        ->and($mismatch->reasons)->toBe(['beneficiary_mismatch']);
});
