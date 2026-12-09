<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPreviewEvaluator;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardSourceCorrectionStatus;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Entitlements\Actions\ApplyRewardSourceCorrectionsAction;
use AIArmada\Rewards\Features\Entitlements\Actions\EvaluateRewardEntitlementAction;
use AIArmada\Rewards\Features\Entitlements\Actions\InvalidateRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecheckRewardSourceAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecordRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Api\RewardPointsEntitlementApi;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\RecheckRewardAwardsJob;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Finance\Api\RewardBudgetApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

function sweepHarness(string $prefix): array
{
    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled(
        $prefix,
        RewardProgramMode::Points,
        ['milestones' => [['key' => 'two', 'target_count' => 2, 'window_days' => 30, 'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts']]]],
    );

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-' . $prefix . '-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));
    $reader->seed(RewardLedgerFixtures::fact('src-' . $prefix . '-2', $memberId));

    $evaluate = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $staff = RewardLedgerFixtures::staffId();

    $held = $evaluate->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-' . $prefix . '-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    )->award->refresh();

    $approved = $evaluate->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-' . $prefix . '-2',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    )->award->refresh();

    (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
        $approved,
        RewardAwardStatus::Approved,
        'user',
        $staff,
        'staff',
        'verified-ok',
        null,
        'op:' . $prefix . ':approve',
        CarbonImmutable::parse('2026-06-16T00:00:00Z'),
    );

    (new RecordRewardMilestoneContributionAction($reader, app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardGratitudePlanner::class)))->handle(
        'user',
        $memberId,
        $program->family_key,
        'two',
        2,
        30,
        RewardComponent::Points,
        ['points' => 25, 'unit' => 'pts'],
        'src-' . $prefix . '-2',
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'attendance',
        CarbonImmutable::parse('2026-06-12T00:00:00Z'),
        (string) $program->getKey(),
    );

    return [$program->refresh(), $held->refresh(), $approved->refresh(), $memberId, $staff];
}

it('reverses tainted keys explicitly with a full report', function (): void {
    [$program, $held, $approved, $memberId, $staff] = sweepHarness('sweep-1');

    $report = ApplyRewardSourceCorrectionsAction::run(
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
        200,
        [
            ['business_key' => 'src-sweep-1-1', 'reason' => 'source-correction', 'evidence' => ['business_key' => 'src-sweep-1-1']],
            ['business_key' => 'src-sweep-1-2', 'reason' => 'confirmed-fraud', 'evidence' => ['business_key' => 'src-sweep-1-2']],
        ],
    );

    expect($report['rejected'])->toContain((string) $held->getKey())
        ->and($report['reversed'])->toContain((string) $approved->getKey())
        ->and($report['contributions'])->toBe(1)
        ->and($report['errors'])->toBe([]);

    expect($held->refresh()->status)->toBe(RewardAwardStatus::Rejected)
        ->and($approved->refresh()->status)->toBe(RewardAwardStatus::Reversed)
        ->and(RewardMilestoneContribution::query()->where('source_business_key', 'src-sweep-1-2')->whereNotNull('revoked_at')->count())->toBe(1);

    $rerun = ApplyRewardSourceCorrectionsAction::run(
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
        200,
        [['business_key' => 'src-sweep-1-1', 'reason' => 'source-correction', 'evidence' => []]],
    );

    expect($rerun['reversed'])->toBe([])
        ->and($rerun['rejected'])->toBe([]);
});

it('sweeps explicit keys through the command and no-ops on an empty source', function (): void {
    [$program, $held, $approved, $memberId, $staff] = sweepHarness('sweep-2');

    $this->artisan('rewards:apply-source-corrections', [
        '--actor' => $staff,
        '--actor-role' => 'staff',
        '--keys' => 'src-sweep-2-1,src-sweep-2-2',
    ])->assertSuccessful();

    expect($held->refresh()->status)->toBe(RewardAwardStatus::Rejected)
        ->and($approved->refresh()->status)->toBe(RewardAwardStatus::Reversed);

    $this->artisan('rewards:apply-source-corrections', [
        '--actor' => $staff,
        '--actor-role' => 'staff',
    ])->assertSuccessful();
});

it('rechecks awards through the fact reader when a correction lands', function (): void {
    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled('sweep-3');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-sweep-3-1', $memberId));

    $award = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-sweep-3-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    )->award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved);

    (new RecheckRewardAwardsJob('src-sweep-3-1'))->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class));

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Approved);

    $reader->seed(RewardLedgerFixtures::fact(
        'src-sweep-3-1',
        $memberId,
        '2026-06-12T00:00:00Z',
        'attendance',
        ['correctionStatus' => RewardSourceCorrectionStatus::Corrected, 'correctionId' => 'corr-1'],
    ));

    (new RecheckRewardAwardsJob('src-sweep-3-1'))->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class));

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);
    expect(RewardAward::query()->whereKey($award->getKey())->firstOrFail()->entries()->count())->toBeGreaterThan(0);
});

it('rechecks through the key source when the key has no readable fact', function (): void {
    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled('sweep-4');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-sweep-4-1', $memberId));

    $award = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        'src-sweep-4-1',
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    )->award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved);

    $keys = new class implements RewardCorrectionKeySource
    {
        public function taintedKeys(int $limit): array
        {
            return [];
        }

        public function causeFor(string $businessKey): ?array
        {
            return $businessKey === 'src-sweep-4-1'
                ? ['reason' => 'source-correction:withdrawn', 'evidence' => ['business_key' => $businessKey]]
                : null;
        }
    };

    (new RecheckRewardAwardsJob('src-sweep-4-unknown'))->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class), $keys);

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Approved);

    $unseeded = new FakeRewardSourceFactReader;

    (new RecheckRewardAwardsJob('src-sweep-4-1'))->handle($unseeded, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class), $keys);

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);
});

it('fans queued evaluation out to each program owner without an ambient owner', function (): void {
    [$owned, $global, $memberId] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('f1-job');

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-f1-job-1', $memberId));
    app()->instance(RewardSourceFactReader::class, $reader);

    EvaluateRewardEntitlementJob::dispatchSync('src-f1-job-1', systemEnumeration: true);

    $awardedProgramIds = RewardAward::query()
        ->where('source_business_key', 'src-f1-job-1')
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

it('rechecks an owned program awards under its own owner without an ambient owner', function (): void {
    [$owned, $global, $memberId, $owner] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('f1-recheck');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-f1-recheck-1', $memberId));

    $award = OwnerContext::withOwner(
        $owner,
        static fn () => (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
            (string) $owned->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-f1-recheck-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ),
    )->award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved);

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $reader->seed(RewardLedgerFixtures::fact(
        'src-f1-recheck-1',
        $memberId,
        '2026-06-12T00:00:00Z',
        'attendance',
        ['correctionStatus' => RewardSourceCorrectionStatus::Corrected, 'correctionId' => 'corr-f1'],
    ));

    (new RecheckRewardAwardsJob('src-f1-recheck-1', systemEnumeration: true))->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class));

    expect($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);
});

it('sweeps owned-program awards and the command exits success without an ambient owner', function (): void {
    [$owned, $global, $memberId, $owner] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('f1-sweep');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-f1-sweep-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));
    $reader->seed(RewardLedgerFixtures::fact('src-f1-sweep-2', $memberId));

    $evaluate = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));
    $staff = RewardLedgerFixtures::staffId();

    $held = OwnerContext::withOwner(
        $owner,
        static fn () => $evaluate->handle(
            (string) $owned->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-f1-sweep-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ),
    )->award->refresh();

    $approved = OwnerContext::withOwner(
        $owner,
        static fn () => $evaluate->handle(
            (string) $owned->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-f1-sweep-2',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ),
    )->award->refresh();

    OwnerContext::withOwner(
        $owner,
        static fn () => (new TransitionRewardAwardAction(app(RewardFinancialReadinessChecker::class), $reader, app(RewardReservationResolver::class), app(RewardGratitudePlanner::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardPreviewEvaluator::class), app(RewardBudgetApi::class), app(RewardPayoutQueryApi::class), app(RewardPointsApi::class), app(RewardBenefitCatalog::class)))->handle(
            $approved,
            RewardAwardStatus::Approved,
            'user',
            $staff,
            'staff',
            'verified-ok',
            null,
            'op:f1-sweep:approve',
            CarbonImmutable::parse('2026-06-16T00:00:00Z'),
        ),
    );

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $report = ApplyRewardSourceCorrectionsAction::run(
        'user',
        $staff,
        'staff',
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
        200,
        [
            ['business_key' => 'src-f1-sweep-1', 'reason' => 'source-correction', 'evidence' => ['business_key' => 'src-f1-sweep-1']],
            ['business_key' => 'src-f1-sweep-2', 'reason' => 'confirmed-fraud', 'evidence' => ['business_key' => 'src-f1-sweep-2']],
        ],
    );

    expect($report['errors'])->toBe([])
        ->and($report['rejected'])->toContain((string) $held->getKey())
        ->and($report['reversed'])->toContain((string) $approved->getKey())
        ->and($held->refresh()->status)->toBe(RewardAwardStatus::Rejected)
        ->and($approved->refresh()->status)->toBe(RewardAwardStatus::Reversed);

    $this->artisan('rewards:apply-source-corrections', [
        '--keys' => 'src-f1-sweep-1,src-f1-sweep-2',
    ])->assertSuccessful();
});

it('records a per-award error for a deleted program owner while the sweep continues', function (): void {
    [$owned, $global, $memberId, $owner] = RewardLedgerFixtures::seedOwnedAndGlobalEnrolled('f1-orphan');

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact('src-f1-orphan-1', $memberId, '2026-06-12T00:00:00Z', 'attendance', ['isAmbiguousDevice' => true]));
    $reader->seed(RewardLedgerFixtures::fact('src-f1-orphan-2', $memberId));

    $evaluate = new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class));

    $orphaned = OwnerContext::withOwner(
        $owner,
        static fn () => $evaluate->handle(
            (string) $owned->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-f1-orphan-1',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ),
    )->award->refresh();

    $globalAward = OwnerContext::withOwner(
        null,
        static fn () => $evaluate->handle(
            (string) $global->getKey(),
            RewardComponent::Points,
            'user',
            $memberId,
            RewardBeneficiaryRole::Recipient,
            'src-f1-orphan-2',
            CarbonImmutable::parse('2026-06-15T00:00:00Z'),
        ),
    )->award->refresh();

    $orphanedAwardId = (string) $orphaned->getKey();
    $owner->delete();

    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    app()->instance(RewardSourceFactReader::class, $reader);

    expect(fn () => (new EvaluateRewardEntitlementJob('src-f1-orphan-1', systemEnumeration: true))->handle($reader, new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardGratitudePlanner::class)))->toThrow(InvalidArgumentException::class, 'deleted owner');

    $report = ApplyRewardSourceCorrectionsAction::run(
        'user',
        RewardLedgerFixtures::staffId(),
        'staff',
        CarbonImmutable::parse('2026-06-20T00:00:00Z'),
        200,
        [
            ['business_key' => 'src-f1-orphan-1', 'reason' => 'source-correction', 'evidence' => ['business_key' => 'src-f1-orphan-1']],
            ['business_key' => 'src-f1-orphan-2', 'reason' => 'source-correction', 'evidence' => ['business_key' => 'src-f1-orphan-2']],
        ],
    );

    expect($report['errors'])->toHaveKey($orphanedAwardId)
        ->and($report['reversed'])->toContain((string) $globalAward->getKey())
        ->and($orphaned->refresh()->status)->toBe(RewardAwardStatus::Held);
});

it('does not widen a tenant-scoped referral reversal or correction sweep to another owner', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    [$program, $held, $approved, $memberId, $staff] = OwnerContext::withOwner($owner, static fn (): array => sweepHarness('tenant-sweep'));
    $key = 'src-tenant-sweep-2';

    OwnerContext::withOwner($other, static function () use ($key, $memberId, $staff): void {
        expect(fn () => app(RewardPointsEntitlementApi::class)->reversePoints(
            $key,
            'user',
            $memberId,
            'recipient',
            'referral-reversal',
            [],
        ))->toThrow(RuntimeException::class, 'outside the current owner scope');

        $report = ApplyRewardSourceCorrectionsAction::run(
            'user',
            $staff,
            'staff',
            null,
            200,
            [['business_key' => $key, 'reason' => 'source-correction', 'evidence' => []]],
        );

        expect($report['reversed'])->toBe([])
            ->and($report['rejected'])->toBe([])
            ->and($report['skipped'])->toBe([])
            ->and($report['errors'])->toBe([])
            ->and($report['contributions'])->toBe(0);
    });

    expect($approved->refresh()->status)->toBe(RewardAwardStatus::Approved)
        ->and(RewardMilestoneContribution::query()->where('source_business_key', $key)->whereNotNull('revoked_at')->count())->toBe(0);

    OwnerContext::withOwner($owner, static function () use ($approved, $key, $staff): void {
        $report = ApplyRewardSourceCorrectionsAction::run(
            'user',
            $staff,
            'staff',
            null,
            200,
            [['business_key' => $key, 'reason' => 'source-correction', 'evidence' => []]],
        );

        expect($report['reversed'])->toContain((string) $approved->getKey())
            ->and($report['contributions'])->toBe(1);
    });
});

it('rechecks confirmed fraud on a current source idempotently', function (): void {
    [$program, , , $memberId] = RewardLedgerFixtures::seedActiveEnrolled('sweep-fraud');
    $reader = new FakeRewardSourceFactReader;
    $key = 'src-sweep-fraud-1';
    $reader->seed(RewardLedgerFixtures::fact($key, $memberId));
    $award = (new EvaluateRewardEntitlementAction($reader, app(RewardPreviewEvaluator::class), app(RewardProgramLockApi::class), app(RewardEnrollmentConsentApi::class), app(RewardBudgetApi::class), app(RewardGratitudePlanner::class)))->handle(
        (string) $program->getKey(),
        RewardComponent::Points,
        'user',
        $memberId,
        RewardBeneficiaryRole::Recipient,
        $key,
        CarbonImmutable::parse('2026-06-15T00:00:00Z'),
    )->award->refresh();

    expect($award->status)->toBe(RewardAwardStatus::Approved);

    $reader->seed(RewardLedgerFixtures::fact($key, $memberId, '2026-06-12T00:00:00Z', 'attendance', [
        'fraudStatus' => RewardSourceFraudStatus::Confirmed,
    ]));

    $job = new RecheckRewardAwardsJob($key);
    $job->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class));
    expect($award->refresh()->status)->toBe(RewardAwardStatus::Reversed);

    $count = $award->entries()->count();
    $job->handle($reader, app(TransitionRewardAwardAction::class), app(InvalidateRewardMilestoneContributionAction::class), app(RewardProgramLockApi::class));
    expect($award->entries()->count())->toBe($count);
});

it('rechecks under the coordinator model connection instead of the facade default', function (): void {
    $name = 'reward_recheck_connection';
    config(['database.connections.' . $name => config('database.connections.' . DB::getDefaultConnection())]);
    $connection = DB::connection($name);
    $original = Model::getConnectionResolver();
    $resolver = new ConnectionResolver([$name => $connection]);
    $resolver->setDefaultConnection($name);
    $key = 'recheck-alternate-connection';
    $reader = Mockery::mock(RewardSourceFactReader::class);
    $reader->shouldReceive('read')->once()->with($key)->andReturnUsing(function () use ($connection): null {
        expect($connection->transactionLevel())->toBe(1);

        return null;
    });

    try {
        expect($connection->transactionLevel())->toBe(0);
        Model::setConnectionResolver($resolver);

        OwnerContext::withOwner(null, fn () => (new RecheckRewardSourceAction(app(RewardProgramLockApi::class), $key, systemEnumeration: true))->handle(
            $reader,
            app(TransitionRewardAwardAction::class),
            app(InvalidateRewardMilestoneContributionAction::class),
        ));

        expect($connection->transactionLevel())->toBe(0);
    } finally {
        Model::setConnectionResolver($original);
        DB::purge($name);
        config(['database.connections.' . $name => null]);
    }
});
