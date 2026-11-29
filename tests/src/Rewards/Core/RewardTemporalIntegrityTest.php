<?php

declare(strict_types=1);

use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardPreviewDecision;
use AIArmada\Rewards\Data\RewardPreviewReason;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Enrollment\Actions\LeaveRewardProgramAction;
use AIArmada\Rewards\Features\Enrollment\Actions\ReacceptRewardTermsAction;
use AIArmada\Rewards\Features\Enrollment\Models\RewardEnrollmentPeriod;
use AIArmada\Rewards\Features\Entitlements\Actions\PreviewRewardQualificationAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Tests\Core\Support\RewardCoreTestFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

it('rejects leave before join and consent before publication', function (): void {
    [$program, $version] = RewardCoreTestFixtures::seedVersionedProgram('core-c3-time');

    $enrollment = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        (string) Str::uuid(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z')
    );

    expect(fn () => LeaveRewardProgramAction::run($enrollment, 'backdated', CarbonImmutable::parse('2026-06-05T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'cannot predate the period join');

    expect(fn () => EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        (string) Str::uuid(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-05-15T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'cannot predate the policy publication');

    expect(fn () => ReacceptRewardTermsAction::run(
        $enrollment,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-05-15T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'cannot predate the policy publication');
});

it('rejects backward acceptance and overlapping rejoin', function (): void {
    [$program, $version] = RewardCoreTestFixtures::seedVersionedProgram('core-c3-mono');

    $memberId = (string) Str::uuid();
    $enrollment = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z')
    );
    ReacceptRewardTermsAction::run(
        $enrollment,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-12T00:00:00Z')
    );

    expect(fn () => ReacceptRewardTermsAction::run(
        $enrollment->refresh(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-11T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'cannot move backwards');

    expect(fn () => ReacceptRewardTermsAction::run(
        $enrollment->refresh(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-05T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'cannot predate the enrollment');

    LeaveRewardProgramAction::run($enrollment->refresh(), 'bye', CarbonImmutable::parse('2026-06-20T00:00:00Z'));

    expect(fn () => ReacceptRewardTermsAction::run(
        $enrollment->refresh(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-21T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'Only active enrollments');

    expect(fn () => EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-15T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'strictly after the last leave');

    expect(fn () => EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-20T00:00:00Z')
    ))->toThrow(InvalidArgumentException::class, 'strictly after the last leave');
});

it('gates gap facts by the relevant period and published lookback', function (): void {
    [$program, $version] = RewardCoreTestFixtures::seedVersionedProgram('core-c3-gap');
    TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
    $program = TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);

    $memberId = (string) Str::uuid();
    $enrollment = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z')
    );
    LeaveRewardProgramAction::run($enrollment, 'gap', CarbonImmutable::parse('2026-06-15T00:00:00Z'));
    EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-25T00:00:00Z')
    );

    $member = ['member_type' => 'user', 'member_id' => $memberId];
    $base = [
        'source_business_key' => 'share-outcome:attendance:c3-gap',
        'outcome' => 'attendance',
        'category' => null,
        'verification' => 'accepted',
        'is_first_time' => true,
        'actor_id' => 'actor-1',
        'sharer_id' => 'sharer-1',
        'is_claimed_identity' => true,
        'is_attributed' => true,
    ];

    $inside = PreviewRewardQualificationAction::run(
        (string) $program->getKey(),
        RewardComponent::Points,
        array_merge($base, ['occurred_at' => '2026-06-17T00:00:00Z']),
        CarbonImmutable::parse('2026-06-26T00:00:00Z'),
        $member,
    );

    expect($inside->decision)->toBe(RewardPreviewDecision::Eligible);

    $outside = PreviewRewardQualificationAction::run(
        (string) $program->getKey(),
        RewardComponent::Points,
        array_merge($base, ['occurred_at' => '2026-05-01T00:00:00Z']),
        CarbonImmutable::parse('2026-06-26T00:00:00Z'),
        $member,
    );

    expect($outside->reasons)->toBe([RewardPreviewReason::OutsidePreclaimLookback]);
});

it('preserves frozen history across leave and rejoin', function (): void {
    [$program, $version] = RewardCoreTestFixtures::seedVersionedProgram('core-c3-frozen');

    $memberId = (string) Str::uuid();
    $enrollment = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z')
    );
    $firstHash = $enrollment->acceptances()->orderBy('seq')->first()->material_terms_hash;

    LeaveRewardProgramAction::run($enrollment, 'bye', CarbonImmutable::parse('2026-06-20T00:00:00Z'));
    $rejoined = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        $memberId,
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-07-10T00:00:00Z')
    );

    $rows = $rejoined->acceptances()->orderBy('seq')->get();
    $periods = $rejoined->periods()->orderBy('seq')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->material_terms_hash)->toBe($firstHash)
        ->and($rows[0]->material_terms_hash)->toBe($version->material_terms_hash)
        ->and($periods)->toHaveCount(2)
        ->and($periods[0]->left_at)->not->toBeNull()
        ->and($periods[1]->left_at)->toBeNull();
});

it('rejects inverted period and enrollment timestamps at model boundaries', function (): void {
    [$program, $version] = RewardCoreTestFixtures::seedVersionedProgram('core-c3-model');

    $enrollment = EnrollRewardMemberAction::run(
        (string) $program->getKey(),
        'user',
        (string) Str::uuid(),
        (string) $version->getKey(),
        'member-portal',
        CarbonImmutable::parse('2026-06-10T00:00:00Z')
    );
    $period = $enrollment->periods()->orderBy('seq')->first();

    expect(fn () => $period->forceFill(['left_at' => CarbonImmutable::parse('2026-06-05T00:00:00Z')])->save())
        ->toThrow(LogicException::class, 'cannot predate');

    expect(fn () => $enrollment->forceFill(['left_at' => CarbonImmutable::parse('2026-06-05T00:00:00Z')])->save())
        ->toThrow(LogicException::class, 'cannot predate');

    expect(fn () => RewardEnrollmentPeriod::query()->create([
        'enrollment_id' => $enrollment->getKey(),
        'seq' => 99,
        'joined_at' => CarbonImmutable::parse('2026-06-10T00:00:00Z'),
        'left_at' => CarbonImmutable::parse('2026-06-05T00:00:00Z'),
        'join_acceptance_id' => $enrollment->current_acceptance_id,
    ]))->toThrow(LogicException::class, 'cannot predate');
});
