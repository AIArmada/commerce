<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAdjustmentKind;
use AIArmada\Rewards\Enums\RewardAdjustmentStatus;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\AdvanceRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\AppendRewardAdjustmentAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\OpenRewardAppealAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAdjustment;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Support\RewardOperationKeys;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function appealHarness(string $source = 'src-appeal-1', array $factOverrides = []): array
{
    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled('ledger-appeal');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($source, $memberId, '2026-06-12T00:00:00Z', 'attendance', $factOverrides));

    $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        $source,
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    return [$result->award->refresh(), $memberId, $reader];
}

it('opens appeals inside the window and refuses late, foreign, and duplicate appeals', function (): void {
    [$award, $memberId] = appealHarness();

    $opened = OpenRewardAppealAction::run($award, 'user', $memberId, 'member', 'amount-looks-wrong', ['note' => 'expected-more'], CarbonImmutable::parse('2026-06-20T00:00:00Z'), 30);

    expect($opened->status)->toBe(RewardAppealStatus::Open)
        ->and($opened->decisions()->count())->toBe(1)
        ->and($opened->window_ends_at)->not->toBeNull();

    expect(fn () => OpenRewardAppealAction::run($award, 'user', $memberId, 'member', 'second-try', null, CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'already runs');

    expect(fn () => OpenRewardAppealAction::run($award, 'user', RewardLedgerFixtures::staffId(), 'member', 'foreign', null, CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'their own awards');

    [$lateAward, $lateMember] = appealHarness('src-appeal-late-1');

    expect(fn () => OpenRewardAppealAction::run($lateAward, 'user', $lateMember, 'member', 'too-late', null, CarbonImmutable::parse('2026-08-20T00:00:00Z'), 30))
        ->toThrow(InvalidArgumentException::class, 'window has closed');

    expect(RewardAppeal::query()->count())->toBe(1);
});

it('reviews appeals with separated identities and appends every decision', function (): void {
    [$award, $memberId] = appealHarness('src-appeal-rev-1');

    $opened = OpenRewardAppealAction::run($award, 'user', $memberId, 'member', 'please-recheck', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'));
    $reviewer = RewardLedgerFixtures::staffId();

    expect(fn () => AdvanceRewardAppealAction::run($opened, RewardAppealStatus::InReview, 'user', $memberId, 'staff', 'self-review', null, CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'opener cannot decide');

    expect(fn () => AdvanceRewardAppealAction::run($opened, RewardAppealStatus::InReview, 'user', $reviewer, 'member', 'member-review', null, CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'staff/admin');

    $inReview = AdvanceRewardAppealAction::run($opened, RewardAppealStatus::InReview, 'user', $reviewer, 'staff', 'taking-case', null, CarbonImmutable::parse('2026-06-21T00:00:00Z'));

    expect($inReview->status)->toBe(RewardAppealStatus::InReview)
        ->and($inReview->in_review_at)->not->toBeNull();

    $upheld = AdvanceRewardAppealAction::run($opened, RewardAppealStatus::Upheld, 'user', $reviewer, 'staff', 'decision-correct', ['checked' => true], CarbonImmutable::parse('2026-06-22T00:00:00Z'));

    expect($upheld->status)->toBe(RewardAppealStatus::Upheld)
        ->and($upheld->decisions()->count())->toBe(3)
        ->and($award->refresh()->status)->toBe(RewardAwardStatus::Approved);

    $closed = AdvanceRewardAppealAction::run($opened, RewardAppealStatus::Closed, 'user', $reviewer, 'staff', 'done', null, CarbonImmutable::parse('2026-06-23T00:00:00Z'));

    expect($closed->status)->toBe(RewardAppealStatus::Closed)
        ->and($closed->closed_at)->not->toBeNull();

    expect(fn () => AdvanceRewardAppealAction::run($opened, RewardAppealStatus::Open, 'user', $reviewer, 'staff', 'reopen', null, CarbonImmutable::parse('2026-06-24T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Invalid appeal transition');
});

it('overturns rejected awards by appending overrides while the original stands', function (): void {
    [$seedProgram, , , $seedMember] = RewardLedgerFixtures::seedActiveEnrolled('ledger-appeal-over');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-appeal-over-1', $seedMember, '2026-06-12T00:00:00Z', 'attendance', ['verification' => RewardVerificationLevel::Unverified]));

    $result = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $seedProgram->getKey(),
        RewardComponent::Points,
        'user',
        $seedMember,
        RewardBeneficiaryRole::Recipient,
        'src-appeal-over-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    );

    $award = $result->award->refresh();
    $memberId = $seedMember;

    expect($award->status)->toBe(RewardAwardStatus::Rejected);

    $reader->seed(RewardLedgerFixtures::fact('src-appeal-over-1', $memberId));

    $opened = OpenRewardAppealAction::run($award, 'user', $memberId, 'member', 'verification-completed', null, CarbonImmutable::parse('2026-06-20T00:00:00Z'));
    $reviewer = RewardLedgerFixtures::staffId();

    $forgedId = (string) Str::uuid();

    foreach ([$forgedId, (string) $opened->getKey()] as $appealId) {
        expect(fn () => app(TransitionRewardAwardAction::class)->handle(
            $award,
            RewardAwardStatus::Approved,
            'user',
            $reviewer,
            'admin',
            'forged-override',
            ['appeal_id' => $appealId, 'override_authority' => 'appeal-merit-override'],
            'appeal-overturn:' . $appealId,
            CarbonImmutable::parse('2026-06-21T00:00:00Z'),
        ))->toThrow(InvalidArgumentException::class, 'overturned appeal belonging to this award');
    }

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Rejected)
        ->and($award->entries()->count())->toBe(1);

    AdvanceRewardAppealAction::run($opened, RewardAppealStatus::InReview, 'user', $reviewer, 'admin', 'taking-case', null, CarbonImmutable::parse('2026-06-21T00:00:00Z'));
    $overturned = (new AdvanceRewardAppealAction(new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class))))->handle($opened, RewardAppealStatus::Overturned, 'user', $reviewer, 'admin', 'evidence-now-qualified', ['review' => 'verified', 'appeal_id' => $forgedId, 'override_authority' => 'untrusted'], CarbonImmutable::parse('2026-06-22T00:00:00Z'));

    expect($overturned->status)->toBe(RewardAppealStatus::Overturned);

    $award = $award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and($award->entries()->count())->toBe(2);

    $entries = $award->entries()->orderBy('seq')->get();

    expect($entries[0]->to_status)->toBe('rejected')
        ->and($entries[1]->to_status)->toBe('approved')
        ->and($entries[1]->reason)->toStartWith('appeal-overturned:')
        ->and($entries[1]->evidence['appeal_id'])->toBe((string) $opened->getKey())
        ->and($entries[1]->evidence['override_authority'])->toBe('appeal-merit-override');
});

it('appends idempotent adjustments and resolves them with separated identities', function (): void {
    [$award, $memberId] = appealHarness('src-appeal-adj-1');

    $staff = RewardLedgerFixtures::staffId();
    $key = RewardOperationKeys::adjustment('adjustment', 'award', (string) $award->getKey(), 'manual-fix-1');

    $first = AppendRewardAdjustmentAction::run(
        RewardAdjustmentKind::Adjustment,
        (string) $award->getKey(),
        null,
        null,
        $key,
        ['type' => 'points', 'points' => 5, 'unit' => 'pts'],
        'user',
        $staff,
        'staff',
        'goodwill-topup',
        null,
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    $replay = AppendRewardAdjustmentAction::run(
        RewardAdjustmentKind::Adjustment,
        (string) $award->getKey(),
        null,
        null,
        $key,
        ['unit' => 'pts', 'points' => 5, 'type' => 'points'],
        'user',
        $staff,
        'staff',
        'goodwill-topup',
        null,
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
    );

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and(RewardAdjustment::query()->count())->toBe(1);

    expect(fn () => AppendRewardAdjustmentAction::run(
        RewardAdjustmentKind::Adjustment,
        (string) $award->getKey(),
        null,
        null,
        $key,
        ['unit' => 'pts', 'points' => 6, 'type' => 'points'],
        'user',
        $staff,
        'staff',
        'goodwill-topup',
    ))->toThrow(InvalidArgumentException::class, 'different terms');

    expect(fn () => AppendRewardAdjustmentAction::run(RewardAdjustmentKind::Adjustment, null, null, null, 'op:free-float', null, 'user', $staff, 'staff', 'floating', null, CarbonImmutable::parse('2026-06-20T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'must attach');

    expect(fn () => app(AppendRewardAdjustmentAction::class)->resolve($first, 'user', $staff, 'staff', 'self-resolve', CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'cannot resolve their own');

    $resolver = RewardLedgerFixtures::staffId();
    $resolved = app(AppendRewardAdjustmentAction::class)->resolve($first, 'user', $resolver, 'admin', 'settled', CarbonImmutable::parse('2026-06-21T00:00:00Z'));

    expect($resolved->status)->toBe(RewardAdjustmentStatus::Resolved)
        ->and($resolved->resolved_at)->not->toBeNull();

    expect(fn () => $resolved->forceFill(['reason' => 'rewritten'])->save())
        ->toThrow(LogicException::class, 'immutable evidence');
});
