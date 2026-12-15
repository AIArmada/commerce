<?php

declare(strict_types=1);

namespace Tests\src\Referrals;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Referrals\Actions\FulfillReferralReward;
use AIArmada\Referrals\Actions\QualifyReferral;
use AIArmada\Referrals\Actions\ReverseReferralReward;
use AIArmada\Referrals\Actions\VerifiedServiceIncentives;
use AIArmada\Referrals\Contracts\VerifiedServiceIncentiveAuthorization;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use Mockery;

uses(ReferralsTestCase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('grants independently approved service vouchers and native points once and compensates both on a verified refund', function (): void {
    $at = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($at);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create();
    $staff = User::factory()->create();
    $recipientType = $referrer->getMorphClass();
    config()->set('rewards.outcomes', ['verified_service_incentive']);
    config()->set('rewards.recipient_types', [$recipientType]);

    $program = $this->newProgram($owner, [
        'qualifier_outcome' => 'verified_service_paid',
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'service-share'],
        'referee_reward' => ['driver' => 'voucher', 'amount_minor' => 1000, 'currency' => 'MYR', 'voucher' => ['type' => 'fixed']],
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $invite = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);

    $event = new VerifiedMerchantEvent('pos', 'service-event-1', 'merchant-1', 'invoice-1', 'service_paid', 10000, 'MYR', $at, null);
    $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
    $verifier->shouldReceive('verify')->with('merchant-1', 'invoice-1', 'service_paid')->andReturnUsing(function () use (&$event): VerifiedMerchantEvent {
        return $event;
    });
    app()->instance(MerchantEventEvidenceVerifier::class, $verifier);
    $incentives = app(VerifiedServiceIncentives::class);

    OwnerContext::withOwner($owner, function () use ($invite, $incentives): void {
        expect(fn () => QualifyReferral::run($invite, 'forged'))->toThrow(AuthorizationException::class)
            ->and(fn () => $incentives->grant($invite->id, 'merchant-1', 'invoice-1', 'service_paid'))->toThrow(AuthorizationException::class)
            ->and(ReferralReward::query()->count())->toBe(0);
    });

    $eligible = Mockery::mock(VerifiedServiceAuthorization::class);
    $eligible->shouldReceive('approvalReference')->withArgs(fn (VerifiedMerchantEvent $source, string $route): bool => $source->providerEventId === 'service-event-1' && $route === 'incentive')->andReturn('approved-service-eligibility');
    app()->instance(VerifiedServiceAuthorization::class, $eligible);
    $grant = Mockery::mock(VerifiedServiceIncentiveAuthorization::class);
    $grant->shouldReceive('approvalReference')->withArgs(fn (VerifiedMerchantEvent $source, string $inviteId, string $programId, string $terms): bool => $source->providerEventId === 'service-event-1' && $inviteId === $invite->id && $programId === $program->id && mb_strlen($terms) === 64)->andReturn('approved-frozen-grant');
    app()->instance(VerifiedServiceIncentiveAuthorization::class, $grant);

    $businessKey = 'referrals:qualified:' . $invite->id . ':referrer';
    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact($businessKey, (string) $referrer->getKey(), $at->toIso8601String(), 'verified_service_incentive', ['actorId' => (string) $invitee->getKey()]));
    app()->instance(RewardSourceFactReader::class, $reader);

    [$rewardProgram, $version] = OwnerContext::withOwner($owner, fn (): array => RewardLedgerFixtures::seedVersionedProgram(
        'verified-service-points',
        RewardProgramMode::Combined,
        [
            'eligibility' => ['outcomes' => ['verified_service_incentive']],
            'milestones' => [['key' => 'two', 'target_count' => 2, 'window_days' => 30, 'reward' => ['type' => 'points', 'points' => 25, 'unit' => 'pts']]],
        ],
        '2026-06-01T00:00:00Z',
        'service-share',
    ));
    OwnerContext::withOwner($owner, function () use ($rewardProgram, $version, $referrer, $recipientType, $at): void {
        TransitionRewardProgramStatusAction::run($rewardProgram, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($rewardProgram, RewardProgramStatus::Active);
        EnrollRewardMemberAction::run((string) $rewardProgram->getKey(), $recipientType, (string) $referrer->getKey(), (string) $version->getKey(), 'member-portal', $at);
    });

    OwnerContext::withOwner($owner, function () use ($incentives, $invite, $at, $staff, $referrer, $recipientType, &$event): void {
        $first = $incentives->grant($invite->id, 'merchant-1', 'invoice-1', 'service_paid');
        $replay = $incentives->grant($invite->id, 'merchant-1', 'invoice-1', 'service_paid');
        expect($first->rewards)->toHaveCount(2)
            ->and($replay->invite->id)->toBe($first->invite->id)
            ->and($first->invite->verified_service_approval_hash)->toBeString()
            ->and(ReferralReward::query()->count())->toBe(2)
            ->and(RewardAward::query()->count())->toBe(1)
            ->and(RewardMilestoneContribution::query()->count())->toBe(0)
            ->and(Voucher::query()->count())->toBe(1)
            ->and(AffiliateConversion::query()->count())->toBe(0);

        foreach ($first->rewards as $reward) {
            expect(fn () => ReverseReferralReward::run($reward->id, 'unverified'))->toThrow(AuthorizationException::class)
                ->and(fn () => $reward->delete())->toThrow(LogicException::class);
        }
        expect(fn () => $first->invite->delete())->toThrow(LogicException::class)
            ->and(fn () => $first->invite->program->delete())->toThrow(LogicException::class);

        $award = RewardAward::query()->sole();
        TransitionRewardAwardAction::run($award, RewardAwardStatus::Approved, 'user', (string) $staff->getKey(), 'staff', 'approve', null, null, $at);
        TransitionRewardAwardAction::run($award, RewardAwardStatus::Fulfilled, 'user', (string) $staff->getKey(), 'staff', 'fulfil', null, null, $at);

        $voucher = Voucher::query()->sole();
        expect($voucher->isActive())->toBeTrue()
            ->and(RewardPointLedger::balancesFor($recipientType, (string) $referrer->getKey(), 'service-share', 'pts', $at->addMinute())->available)->toBe(10);

        $event = new VerifiedMerchantEvent('pos', 'service-event-1', 'merchant-1', 'invoice-1', 'service_paid', 20000, 'MYR', $at, null);
        expect(fn () => $incentives->grant($invite->id, 'merchant-1', 'invoice-1', 'service_paid'))->toThrow(LogicException::class);
        $event = new VerifiedMerchantEvent('pos', 'service-event-1', 'merchant-1', 'invoice-1', 'service_paid', 10000, 'MYR', $at, null);

        $correction = new VerifiedMerchantCorrection('pos', 'refund-event-1', 'pos', 'service-event-1', 'merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust', 10000, 9000, 'MYR', $at);
        $corrections = Mockery::mock(MerchantCorrectionEvidenceVerifier::class);
        $alias = new VerifiedMerchantCorrection('pos', 'different-refund-event', 'pos', 'service-event-1', 'merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust', 10000, 9000, 'MYR', $at);
        $corrections->shouldReceive('verify')->with('merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust')->times(3)->andReturn($correction, $correction, $alias);
        app()->instance(MerchantCorrectionEvidenceVerifier::class, $corrections);

        $reversed = $incentives->reverse($invite->id, 'merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust');
        $incentives->reverse($invite->id, 'merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust');
        expect(fn () => $incentives->reverse($invite->id, 'merchant-1', 'invoice-1', 'service_paid', 'refund-1', 'adjust'))->toThrow(LogicException::class);
        $incentives->grant($invite->id, 'merchant-1', 'invoice-1', 'service_paid');

        expect($reversed->invite->verified_service_correction_hash)->toBe($correction->termsHash())
            ->and(ReferralReward::query()->where('status', ReferralRewardStatus::Reversed)->count())->toBe(2)
            ->and($award->refresh()->status)->toBe(RewardAwardStatus::Reversed)
            ->and($voucher->refresh()->isActive())->toBeFalse()
            ->and(RewardPointLedger::balancesFor($recipientType, (string) $referrer->getKey(), 'service-share', 'pts', $at->addMinute())->available)->toBe(0)
            ->and(RewardAward::query()->count())->toBe(1)
            ->and(Voucher::query()->count())->toBe(1)
            ->and(AffiliateConversion::query()->count())->toBe(0);
    });
});

it('cancels an unfulfilled service incentive on verified correction without minting a voucher', function (): void {
    $at = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($at);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create();
    $program = $this->newProgram($owner, [
        'qualifier_outcome' => 'verified_service_paid',
        'referrer_reward' => null,
        'referee_reward' => ['driver' => 'voucher', 'amount_minor' => 1000, 'currency' => 'MYR', 'voucher' => ['type' => 'fixed']],
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $invite = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);

    $event = new VerifiedMerchantEvent('pos', 'service-event-2', 'merchant-2', 'invoice-2', 'service_paid', 10000, 'MYR', $at, null);
    $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
    $verifier->shouldReceive('verify')->andReturn($event);
    app()->instance(MerchantEventEvidenceVerifier::class, $verifier);
    $eligibility = Mockery::mock(VerifiedServiceAuthorization::class);
    $eligibility->shouldReceive('approvalReference')->with($event, 'incentive')->once()->andReturn('approved-eligibility');
    app()->instance(VerifiedServiceAuthorization::class, $eligibility);
    $grant = Mockery::mock(VerifiedServiceIncentiveAuthorization::class);
    $grant->shouldReceive('approvalReference')->once()->andReturn('approved-grant');
    app()->instance(VerifiedServiceIncentiveAuthorization::class, $grant);

    $correction = new VerifiedMerchantCorrection('pos', 'refund-event-2', 'pos', 'service-event-2', 'merchant-2', 'invoice-2', 'service_paid', 'refund-2', 'void', 10000, 0, 'MYR', $at);
    $corrections = Mockery::mock(MerchantCorrectionEvidenceVerifier::class);
    $corrections->shouldReceive('verify')->andReturn($correction);
    app()->instance(MerchantCorrectionEvidenceVerifier::class, $corrections);

    OwnerContext::withOwner($owner, function () use ($invite): void {
        $pending = app(QualifyReferral::class)->verifiedService($invite->id, 'merchant-2', 'invoice-2', 'service_paid');
        expect($pending->rewards[0]->status)->toBe(ReferralRewardStatus::Pending);

        $reversed = app(VerifiedServiceIncentives::class)->reverse($invite->id, 'merchant-2', 'invoice-2', 'service_paid', 'refund-2', 'void');
        expect($reversed->rewards[0]->status)->toBe(ReferralRewardStatus::Reversed)
            ->and($reversed->rewards[0]->fulfilled_at)->toBeNull()
            ->and(fn () => FulfillReferralReward::run($reversed->rewards[0]))->toThrow(LogicException::class)
            ->and(Voucher::query()->count())->toBe(0);
    });
});
