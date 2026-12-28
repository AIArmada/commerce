<?php

declare(strict_types=1);

use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardBadgeStatus;
use AIArmada\Rewards\Enums\RewardMilestoneStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Entitlements\Actions\GrantRewardBadgeAction;
use AIArmada\Rewards\Features\Entitlements\Actions\InvalidateRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecordRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RevokeRewardBadgeAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardBadgeGrant;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Queries\RewardEvaluationCandidates;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function milestoneProgram(string $prefix, string $key, int $target, int $window, array $reward, RewardProgramMode $mode = RewardProgramMode::Points): array
{
    $milestones = [['key' => $key, 'target_count' => $target, 'window_days' => $window, 'reward' => $reward]];

    [$program, $version, $enrollment, $memberId] = RewardLedgerFixtures::seedActiveEnrolled(
        $prefix,
        $mode,
        ['milestones' => $milestones],
    );

    $reader = new FakeRewardSourceFactReader;

    return [$program, $memberId, $reader];
}

function milestoneRecord($reader, string $recipient, string $family, string $key, int $target, int $window, $component, array $reward, string $source, string $occurred, string $programId): array
{
    $reader->seed(RewardLedgerFixtures::fact($source, $recipient, $occurred));

    return (new RecordRewardMilestoneContributionAction($reader))->handle(
        'user',
        $recipient,
        $family,
        $key,
        $target,
        $window,
        $component,
        $reward,
        $source,
        'user',
        $recipient,
        RewardBeneficiaryRole::Recipient,
        'attendance',
        CarbonImmutable::parse($occurred),
        $programId,
    );
}

it('grants badges idempotently and revokes with retained history', function (): void {
    $recipient = (string) Str::uuid();
    $family = 'badge-fam-' . Str::lower(Str::random(4));
    $staff = RewardLedgerFixtures::staffId();

    $first = GrantRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', null, null, 'user', $staff, 'staff', 'earned', null, CarbonImmutable::parse('2026-06-15T00:00:00Z'));
    $replay = GrantRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', null, null, 'user', $staff, 'staff', 'earned', null, CarbonImmutable::parse('2026-06-15T00:00:00Z'));

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and(RewardBadgeGrant::query()->count())->toBe(1);

    $revoked = RevokeRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', 'user', $staff, 'staff', 'source-error', CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect($revoked->status)->toBe(RewardBadgeStatus::Revoked)
        ->and($revoked->revoked_at)->not->toBeNull();

    $noop = RevokeRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', 'user', $staff, 'staff', 'again', CarbonImmutable::parse('2026-06-17T00:00:00Z'));

    expect($noop)->toBeNull();

    $regrant = GrantRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', null, null, 'user', $staff, 'staff', 're-earned', null, CarbonImmutable::parse('2026-06-18T00:00:00Z'));

    expect($regrant->seq)->toBe(2)
        ->and($regrant->status)->toBe(RewardBadgeStatus::Granted)
        ->and(RewardBadgeGrant::query()->count())->toBe(2);

    expect(fn () => RevokeRewardBadgeAction::run('user', $recipient, $family, 'first-milestone', 'user', $recipient, 'member', 'self-revoke', CarbonImmutable::parse('2026-06-19T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'staff/admin/system');
});

it('records contributions into deterministic cycles and achieves exactly once', function (): void {
    [$program, $recipient, $reader] = milestoneProgram('ledger-mile', 'three-checkins', 3, 30, ['type' => 'points', 'points' => 25, 'unit' => 'pts']);
    $family = $program->family_key;

    $record = fn (string $source, string $occurred): array => milestoneRecord(
        $reader,
        $recipient,
        $family,
        'three-checkins',
        3,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        $source,
        $occurred,
        (string) $program->getKey(),
    );

    $one = $record('src-mile-1', '2026-06-10T00:00:00Z');
    $two = $record('src-mile-2', '2026-06-15T00:00:00Z');

    expect($one['achieved'])->toBeFalse()
        ->and($two['achieved'])->toBeFalse()
        ->and((string) $one['cycle']->getKey())->toBe((string) $two['cycle']->getKey())
        ->and($two['cycle']->current_count)->toBe(2);

    $duplicate = $record('src-mile-1', '2026-06-10T00:00:00Z');

    expect($duplicate['achieved'])->toBeFalse()
        ->and((string) $duplicate['contribution']->getKey())->toBe((string) $one['contribution']->getKey())
        ->and(RewardMilestoneContribution::query()->count())->toBe(2);

    $three = $record('src-mile-3', '2026-06-20T00:00:00Z');

    expect($three['achieved'])->toBeTrue()
        ->and($three['cycle']->status)->toBe(RewardMilestoneStatus::Achieved)
        ->and($three['cycle']->award_id)->not->toBeNull();

    $award = RewardAward::query()->whereKey($three['cycle']->award_id)->firstOrFail();

    expect($award->status)->toBe(RewardAwardStatus::Approved)
        ->and($award->amount_snapshot)->toEqual(['type' => 'points', 'points' => 25, 'unit' => 'pts'])
        ->and($award->policy_version_id)->not->toBeNull()
        ->and($award->enrollment_id)->not->toBeNull()
        ->and($award->acceptance_id)->not->toBeNull()
        ->and($award->source_business_key)->toBe('milestone:' . $family . ':three-checkins:' . $three['cycle']->window_start->format('Y-m-d'));

    $four = $record('src-mile-4', '2026-06-25T00:00:00Z');

    expect($four['achieved'])->toBeFalse()
        ->and(RewardAward::query()->count())->toBe(1);
});

it('splits fixed windows deterministically and rejects definition mismatches', function (): void {
    [$program, $recipient, $reader] = milestoneProgram('ledger-milew', 'monthly-three', 3, 30, ['type' => 'points', 'points' => 25, 'unit' => 'pts']);
    $family = $program->family_key;

    $june = milestoneRecord(
        $reader,
        $recipient,
        $family,
        'monthly-three',
        3,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        'src-milew-1',
        '2026-06-10T00:00:00Z',
        (string) $program->getKey(),
    );

    $july = milestoneRecord(
        $reader,
        $recipient,
        $family,
        'monthly-three',
        3,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        'src-milew-2',
        '2026-07-20T00:00:00Z',
        (string) $program->getKey(),
    );

    expect((string) $june['cycle']->getKey())->not->toBe((string) $july['cycle']->getKey())
        ->and($june['cycle']->window_start->toIso8601String())->not->toBe($july['cycle']->window_start->toIso8601String());

    $reader->seed(RewardLedgerFixtures::fact('src-milew-3', $recipient, '2026-06-12T00:00:00Z'));

    expect(fn () => (new RecordRewardMilestoneContributionAction($reader))->handle(
        'user',
        $recipient,
        $family,
        'monthly-three',
        5,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        'src-milew-3',
        'user',
        $recipient,
        RewardBeneficiaryRole::Recipient,
        'attendance',
        CarbonImmutable::parse('2026-06-12T00:00:00Z'),
        (string) $program->getKey(),
    ))->toThrow(InvalidArgumentException::class, 'definition mismatches');

    expect(fn () => RecordRewardMilestoneContributionAction::run(
        'user',
        $recipient,
        $family,
        'cash-mile',
        2,
        30,
        RewardComponent::Cash,
        ['minor_units' => 100, 'currency' => 'MYR'],
        'src-milew-4',
        'user',
        $recipient,
        RewardBeneficiaryRole::Participant,
        'attendance',
        CarbonImmutable::parse('2026-06-12T00:00:00Z'),
        (string) $program->getKey(),
    ))->toThrow(InvalidArgumentException::class, 'WP6 finance scope');
});

it('revokes contributor corrections consistently, reversing grants and retaining history', function (): void {
    [$program, $recipient, $reader] = milestoneProgram('ledger-milei', 'two-saves', 2, 30, ['type' => 'badge', 'badge_key' => 'steady-saver'], RewardProgramMode::Badges);
    $family = $program->family_key;

    $sources = ['src-milei-1', 'src-milei-2'];
    $last = null;

    foreach ($sources as $index => $source) {
        $last = milestoneRecord(
            $reader,
            $recipient,
            $family,
            'two-saves',
            2,
            30,
            RewardComponent::Badge,
            ['badge_key' => 'steady-saver'],
            $source,
            '2026-06-' . ($index + 10) . 'T00:00:00Z',
            (string) $program->getKey(),
        );
    }

    expect($last['achieved'])->toBeTrue();

    $award = RewardAward::query()->whereKey($last['cycle']->award_id)->firstOrFail();
    $staff = RewardLedgerFixtures::staffId();

    (new TransitionRewardAwardAction(null, $reader))->handle($award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'grant', null, null, CarbonImmutable::parse('2026-06-12T00:00:00Z'));

    expect(RewardBadgeGrant::query()->where('award_id', $award->getKey())->where('status', RewardBadgeStatus::Granted)->count())->toBe(1);

    $contribution = RewardMilestoneContribution::query()->where('source_business_key', 'src-milei-1')->firstOrFail();

    $cycle = InvalidateRewardMilestoneContributionAction::run($contribution, 'user', $staff, 'staff', 'source-corrected', CarbonImmutable::parse('2026-06-13T00:00:00Z'));

    expect($cycle->status)->toBe(RewardMilestoneStatus::Invalidated)
        ->and($cycle->current_count)->toBe(1)
        ->and($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);

    expect(RewardBadgeGrant::query()->where('award_id', $award->getKey())->where('status', RewardBadgeStatus::Revoked)->count())->toBe(1)
        ->and(RewardMilestoneContribution::query()->count())->toBe(2)
        ->and($contribution->refresh()->revoked_at)->not->toBeNull();

    $entryCount = $award->entries()->count();
    $replay = InvalidateRewardMilestoneContributionAction::run($contribution, 'user', $staff, 'staff', 'source-corrected', CarbonImmutable::parse('2026-06-13T00:00:00Z'));

    expect($replay->current_count)->toBe(1)
        ->and($award->refresh()->entries()->count())->toBe($entryCount);
});

it('keeps achieved milestones when corrections stay above target', function (): void {
    [$program, $recipient, $reader] = milestoneProgram('ledger-milea', 'two-plus', 2, 30, ['type' => 'points', 'points' => 25, 'unit' => 'pts']);
    $family = $program->family_key;

    foreach (['src-milea-1', 'src-milea-2', 'src-milea-3'] as $index => $source) {
        milestoneRecord(
            $reader,
            $recipient,
            $family,
            'two-plus',
            2,
            30,
            RewardComponent::Points,
            ['points' => 25, 'unit' => 'pts'],
            $source,
            '2026-06-' . ($index + 10) . 'T00:00:00Z',
            (string) $program->getKey(),
        );
    }

    $staff = RewardLedgerFixtures::staffId();
    $first = RewardMilestoneContribution::query()->where('source_business_key', 'src-milea-1')->firstOrFail();

    $cycle = InvalidateRewardMilestoneContributionAction::run($first, 'user', $staff, 'staff', 'one-bad-source', CarbonImmutable::parse('2026-06-13T00:00:00Z'));

    expect($cycle->status)->toBe(RewardMilestoneStatus::Achieved)
        ->and($cycle->current_count)->toBe(2)
        ->and(RewardPointLot::query()->count())->toBe(0);
});

it('refuses badge grants scoped to an unknown program', function (): void {
    $staff = (string) Str::uuid();

    expect(fn () => GrantRewardBadgeAction::run(
        'user',
        (string) Str::uuid(),
        'badge-scope',
        'scope-test',
        (string) Str::uuid(),
        null,
        'user',
        $staff,
        'staff',
        'scope-check',
    ))->toThrow(InvalidArgumentException::class, 'Unknown reward program.');
});

it('applies program eligibility categories first-only and holds to milestone qualification', function (): void {
    $milestone = ['key' => 'gated', 'target_count' => 2, 'window_days' => 30, 'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts']];
    $at = CarbonImmutable::parse('2026-06-15T00:00:00Z');
    $milestoneCount = static fn (array $candidates, string $programId): int => array_sum(array_map(
        static fn (array $candidate): int => count($candidate['milestones']),
        array_values(array_filter($candidates, static fn (array $candidate): bool => $candidate['program']->id === $programId)),
    ));

    [$categoryProgram, , , $categoryMember] = RewardLedgerFixtures::seedActiveEnrolled('mile-gate-cat', RewardProgramMode::Points, [
        'milestones' => [$milestone],
        'eligibility' => ['categories' => ['family-night']],
    ]);
    $categoryReader = new FakeRewardSourceFactReader;
    $categoryFact = RewardLedgerFixtures::fact('src-mile-gate-cat-1', $categoryMember);
    $categoryReader->seed($categoryFact);

    expect($milestoneCount(RewardEvaluationCandidates::for($categoryFact, $at), (string) $categoryProgram->getKey()))->toBe(0)
        ->and(fn () => (new RecordRewardMilestoneContributionAction($categoryReader))->handle(
            'user',
            $categoryMember,
            $categoryProgram->family_key,
            'gated',
            2,
            30,
            RewardComponent::Points,
            ['points' => 25, 'unit' => 'pts'],
            'src-mile-gate-cat-1',
            'user',
            $categoryMember,
            RewardBeneficiaryRole::Recipient,
            'attendance',
            CarbonImmutable::parse('2026-06-12T00:00:00Z'),
            (string) $categoryProgram->getKey(),
        ))->toThrow(InvalidArgumentException::class, 'category');

    [$firstProgram, , , $firstMember] = RewardLedgerFixtures::seedActiveEnrolled('mile-gate-first', RewardProgramMode::Points, [
        'milestones' => [$milestone],
        'eligibility' => ['first_only' => true],
    ]);
    $firstReader = new FakeRewardSourceFactReader;
    $firstFact = RewardLedgerFixtures::fact('src-mile-gate-first-1', $firstMember, '2026-06-12T00:00:00Z', 'attendance', ['isFirstTime' => false]);
    $firstReader->seed($firstFact);

    expect($milestoneCount(RewardEvaluationCandidates::for($firstFact, $at), (string) $firstProgram->getKey()))->toBe(0)
        ->and(fn () => (new RecordRewardMilestoneContributionAction($firstReader))->handle(
            'user',
            $firstMember,
            $firstProgram->family_key,
            'gated',
            2,
            30,
            RewardComponent::Points,
            ['points' => 25, 'unit' => 'pts'],
            'src-mile-gate-first-1',
            'user',
            $firstMember,
            RewardBeneficiaryRole::Recipient,
            'attendance',
            CarbonImmutable::parse('2026-06-12T00:00:00Z'),
            (string) $firstProgram->getKey(),
        ))->toThrow(InvalidArgumentException::class, 'recurring');

    [$holdProgram, , , $holdMember] = RewardLedgerFixtures::seedActiveEnrolled('mile-gate-hold', RewardProgramMode::Points, [
        'milestones' => [$milestone],
        'holds' => ['manual_review_outcomes' => ['attendance']],
    ]);
    $holdReader = new FakeRewardSourceFactReader;
    $holdFact = RewardLedgerFixtures::fact('src-mile-gate-hold-1', $holdMember);
    $holdReader->seed($holdFact);

    expect($milestoneCount(RewardEvaluationCandidates::for($holdFact, $at), (string) $holdProgram->getKey()))->toBe(0)
        ->and(fn () => (new RecordRewardMilestoneContributionAction($holdReader))->handle(
            'user',
            $holdMember,
            $holdProgram->family_key,
            'gated',
            2,
            30,
            RewardComponent::Points,
            ['points' => 25, 'unit' => 'pts'],
            'src-mile-gate-hold-1',
            'user',
            $holdMember,
            RewardBeneficiaryRole::Recipient,
            'attendance',
            CarbonImmutable::parse('2026-06-12T00:00:00Z'),
            (string) $holdProgram->getKey(),
        ))->toThrow(InvalidArgumentException::class, 'policy hold');

    [$ambiguousProgram, , , $ambiguousMember] = RewardLedgerFixtures::seedActiveEnrolled('mile-gate-ambig', RewardProgramMode::Points, [
        'milestones' => [$milestone],
    ]);
    $ambiguousReader = new FakeRewardSourceFactReader;
    $ambiguousFact = RewardLedgerFixtures::fact('src-mile-gate-ambig-1', $ambiguousMember, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]);
    $ambiguousReader->seed($ambiguousFact);

    expect($milestoneCount(RewardEvaluationCandidates::for($ambiguousFact, $at), (string) $ambiguousProgram->getKey()))->toBe(0)
        ->and(fn () => (new RecordRewardMilestoneContributionAction($ambiguousReader))->handle(
            'user',
            $ambiguousMember,
            $ambiguousProgram->family_key,
            'gated',
            2,
            30,
            RewardComponent::Points,
            ['points' => 25, 'unit' => 'pts'],
            'src-mile-gate-ambig-1',
            'user',
            $ambiguousMember,
            RewardBeneficiaryRole::Recipient,
            'attendance',
            CarbonImmutable::parse('2026-06-12T00:00:00Z'),
            (string) $ambiguousProgram->getKey(),
        ))->toThrow(InvalidArgumentException::class, 'policy hold');
});

it('uses the frozen milestone verification minimum and first-only gate at fulfillment', function (): void {
    $milestone = [
        'key' => 'strict-mile',
        'target_count' => 1,
        'window_days' => 30,
        'min_verification' => 'staff_verified',
        'first_only' => true,
        'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts'],
    ];
    $source = 'src-mile-recheck-1';

    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled('mile-recheck', RewardProgramMode::Points, [
        'milestones' => [$milestone],
        'eligibility' => ['min_verification' => 'accepted', 'first_only' => false],
    ]);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($source, $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'verification' => RewardVerificationLevel::StaffVerified,
        'isFirstTime' => true,
    ]));

    $result = (new RecordRewardMilestoneContributionAction($reader))->handle(
        'user',
        $memberId,
        $program->family_key,
        'strict-mile',
        1,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        $source,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'attendance',
        CarbonImmutable::parse('2026-06-12T00:00:00Z'),
        (string) $program->getKey(),
    );

    expect($result['achieved'])->toBeTrue();

    $award = RewardAward::query()->whereKey($result['cycle']->award_id)->firstOrFail();
    $staff = RewardLedgerFixtures::staffId();
    $transition = new TransitionRewardAwardAction(null, $reader);

    $reader->seed(RewardLedgerFixtures::fact($source, $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'verification' => RewardVerificationLevel::Accepted,
        'isFirstTime' => true,
    ]));

    expect(fn () => $transition->handle($award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'verification_insufficient');

    $reader->seed(RewardLedgerFixtures::fact($source, $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'verification' => RewardVerificationLevel::StaffVerified,
        'isFirstTime' => false,
    ]));

    expect(fn () => $transition->handle($award, RewardAwardStatus::Fulfilled, 'user', $staff, 'staff', 'fulfill', null, null, CarbonImmutable::parse('2026-06-15T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'first-time');
});
