<?php

declare(strict_types=1);

namespace Tests\src\Referrals;

use AIArmada\Affiliates\Data\AffiliateAwardDecision;
use AIArmada\Affiliates\Data\AffiliateAwardProposal;
use AIArmada\Affiliates\Data\AwardRecipient;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Referrals\Actions\AcceptReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralProgram;
use AIArmada\Referrals\Actions\ExpireReferralInvites;
use AIArmada\Referrals\Actions\FulfillReferralReward;
use AIArmada\Referrals\Actions\QualifyReferral;
use AIArmada\Referrals\Actions\ResolveReferralInviteLandingAction;
use AIArmada\Referrals\Actions\Results\ReferralInviteCreationResult;
use AIArmada\Referrals\Actions\ReverseReferralReward;
use AIArmada\Referrals\Actions\RevokeReferralInvite;
use AIArmada\Referrals\Actions\TransitionReferralProgramStatus;
use AIArmada\Referrals\Actions\UpdateReferralProgram;
use AIArmada\Referrals\Contracts\ReferralAffiliateResolver;
use AIArmada\Referrals\Contracts\ReferralRewardFulfillment;
use AIArmada\Referrals\Data\ReferralFulfillmentResult;
use AIArmada\Referrals\Data\ReferralRewardContext;
use AIArmada\Referrals\Drivers\VouchersReferralFulfillment;
use AIArmada\Referrals\Enums\ReferralInviteLandingOutcome;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Enums\ReferralProgramStatus;
use AIArmada\Referrals\Enums\ReferralRewardStatus;
use AIArmada\Referrals\Exceptions\ReferralAlreadyClaimedException;
use AIArmada\Referrals\Exceptions\ReferralFulfillmentException;
use AIArmada\Referrals\Exceptions\ReferralInviteNotFoundException;
use AIArmada\Referrals\Exceptions\ReferralProgramAttributeException;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Referrals\Models\ReferralProgram;
use AIArmada\Referrals\Models\ReferralReward;
use AIArmada\Referrals\Persistence\ReferralRewardContextMapper;
use AIArmada\Referrals\Support\ReferralAffiliateAwardPolicy;
use AIArmada\Referrals\Support\ReferralContactNormalizer;
use AIArmada\Referrals\Support\ReferralProgramAttributeNormalizer;
use AIArmada\Referrals\Support\ReferralProgramGuard;
use AIArmada\Referrals\Support\ReferralRewardSpecValidator;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardReservationSubmissionStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardMilestoneStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Enrollment\Actions\EnrollRewardMemberAction;
use AIArmada\Rewards\Features\Entitlements\Actions\ApplyRewardSourceCorrectionsAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneCycle;
use AIArmada\Rewards\Features\Points\Actions\MarkRewardReservationSubmittedAction;
use AIArmada\Rewards\Features\Points\Actions\ReserveRewardPointsAction;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use AIArmada\Vouchers\Exceptions\InvalidVoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Actions\ValidateVoucherCode;
use AIArmada\Vouchers\Features\Lifecycle\Actions\RecordVoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Mockery;
use RuntimeException;

uses(ReferralsTestCase::class);

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('completes a two-sided referral lifecycle and rewards the invite', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'first.member@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email, $referrer->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:' . $invitee->getKey()));

    expect($qualified->rewards)->toHaveCount(2);

    foreach ($qualified->rewards as $index => $reward) {
        OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward, 'receipt-' . $index));
    }

    expect($accepted->fresh()->status)->toBe(ReferralInviteStatus::Rewarded)
        ->and($accepted->fresh()->rewarded_at)->not->toBeNull()
        ->and($accepted->rewards()->where('status', ReferralRewardStatus::Fulfilled->value)->count())->toBe(2);
});

it('returns an existing live invite to the same referrer and rejects a second referrer', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $secondReferrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'claim@example.com']);
    $program = $this->newProgram($owner);
    $first = $this->newInvite($owner, $program, $referrer, 'claim@example.com');
    $reissued = $this->newInvite($owner, $program, $referrer, 'claim@example.com');

    expect($reissued->invite->is($first->invite))->toBeTrue()
        ->and($reissued->token)->toBeString()
        ->and($reissued->invite->token_hash)->toBe(hash('sha256', $reissued->token))
        ->and($reissued->invite->token_hash)->not->toBe(hash('sha256', $first->token));

    expect(fn () => $this->acceptInvite($owner, (string) $first->token, $invitee, $invitee->email))
        ->toThrow(ReferralInviteNotFoundException::class);

    $accepted = $this->acceptInvite($owner, (string) $reissued->token, $invitee, $invitee->email);
    $acceptedTokenHash = $accepted->token_hash;
    $acceptedReissue = $this->newInvite($owner, $program, $referrer, 'claim@example.com');

    expect($acceptedReissue->invite->status)->toBe(ReferralInviteStatus::Accepted)
        ->and($acceptedReissue->token)->toBeNull()
        ->and($acceptedReissue->invite->token_hash)->toBe($acceptedTokenHash);

    expect(fn () => $this->newInvite($owner, $program, $secondReferrer, 'claim@example.com'))
        ->toThrow(ReferralAlreadyClaimedException::class);
});

it('expires a stale pending invite before creating a replacement', function (): void {
    $start = CarbonImmutable::parse('2026-01-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $expired = $this->newInvite($owner, $program, $referrer, 'expired-reissue@example.com');
    CarbonImmutable::setTestNow($start->addDays(2));

    $replacement = $this->newInvite($owner, $program, $referrer, 'expired-reissue@example.com');

    expect($replacement->invite->is($expired->invite))->toBeFalse()
        ->and($replacement->token)->toBeString()
        ->and($expired->invite->fresh()->status)->toBe(ReferralInviteStatus::Expired);
});

it('rejects a self-invite when the host supplies the referrer contact', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create(['email' => 'owner@example.com']);
    $program = $this->newProgram($owner);

    expect(fn () => $this->newInvite($owner, $program, $referrer, ' OWNER@example.com ', $referrer->email))
        ->toThrow(LogicException::class, 'cannot invite their own contact');
});

it('rejects acceptance with a different contact or by the referrer and leaves the invite pending', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create();
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, 'addressed@example.com');

    expect(fn () => $this->acceptInvite($owner, (string) $created->token, $invitee, 'wrong@example.com'))
        ->toThrow(ReferralInviteNotFoundException::class);

    expect($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);

    expect(fn () => $this->acceptInvite($owner, (string) $created->token, $referrer, 'addressed@example.com'))
        ->toThrow(ReferralInviteNotFoundException::class);

    expect($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
});

it('rejects acceptance after the invite expiry instant', function (): void {
    $start = CarbonImmutable::parse('2026-01-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'expired@example.com']);
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    CarbonImmutable::setTestNow($start->addDays(2));

    expect(fn () => $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email))
        ->toThrow(ReferralInviteNotFoundException::class);
});

it('rejects qualification after an accepted invite expires', function (): void {
    $start = CarbonImmutable::parse('2026-02-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'late-registration@example.com']);
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    CarbonImmutable::setTestNow($start->addDays(2));

    expect(fn () => OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'late-registration')))
        ->toThrow(LogicException::class, 'expired referral invite');
});

it('rejects qualification before the invite acceptance instant', function (): void {
    $start = CarbonImmutable::parse('2026-02-10 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'backdated@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    CarbonImmutable::setTestNow($start->addHour());
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);

    expect(fn () => OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:backdated', $start->addMinutes(30)),
    ))->toThrow(LogicException::class, 'before the invite was accepted');

    expect($accepted->fresh()->status)->toBe(ReferralInviteStatus::Accepted)
        ->and($accepted->fresh()->qualified_at)->toBeNull();
});

it('keeps revoked invites terminal', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'revoked@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $revoked = OwnerContext::withOwner($owner, fn (): ReferralInvite => RevokeReferralInvite::run($created->invite, 'requested'));

    expect($revoked->status)->toBe(ReferralInviteStatus::Revoked)
        ->and($revoked->revoked_at)->not->toBeNull()
        ->and(fn () => $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email))
        ->toThrow(ReferralInviteNotFoundException::class);
});

it('replays qualification for the same or another key without creating more rewards', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'replay@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);

    $first = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:replay'));
    $sameKey = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:replay'));
    $differentKey = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:other'));

    expect($first->rewards)->toHaveCount(2)
        ->and($sameKey->rewards)->toHaveCount(2)
        ->and($differentKey->rewards)->toHaveCount(2)
        ->and(ReferralReward::query()->where('invite_id', $accepted->getKey())->count())->toBe(2)
        ->and($accepted->fresh()->qualification_business_key)->toBe('registration:replay');
});

it('enforces the per-referrer monthly qualification cap', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $firstInvitee = User::factory()->create(['email' => 'cap-one@example.com']);
    $secondInvitee = User::factory()->create(['email' => 'cap-two@example.com']);
    $program = $this->newProgram($owner, ['max_qualified_per_referrer_per_month' => 1]);
    $first = $this->newInvite($owner, $program, $referrer, $firstInvitee->email);
    $second = $this->newInvite($owner, $program, $referrer, $secondInvitee->email);
    $firstAccepted = $this->acceptInvite($owner, (string) $first->token, $firstInvitee, $firstInvitee->email);
    $secondAccepted = $this->acceptInvite($owner, (string) $second->token, $secondInvitee, $secondInvitee->email);

    OwnerContext::withOwner($owner, fn () => QualifyReferral::run($firstAccepted, 'registration:cap-one'));

    expect(fn () => OwnerContext::withOwner($owner, fn () => QualifyReferral::run($secondAccepted, 'registration:cap-two')))
        ->toThrow(LogicException::class, 'monthly qualification cap');
});

it('enforces the active invite cap for a referrer', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner, ['max_invites_per_referrer' => 1]);
    $this->newInvite($owner, $program, $referrer, 'cap-first@example.com');

    expect(fn () => $this->newInvite($owner, $program, $referrer, 'cap-second@example.com'))
        ->toThrow(LogicException::class, 'invite cap');
});

it('prevents another owner from resolving, accepting, qualifying, or fulfilling another owners records', function (): void {
    $ownerA = $this->newOwner();
    $ownerB = $this->newOwner();
    $referrer = User::factory()->create();
    $pendingInvitee = User::factory()->create(['email' => 'tenant-pending@example.com']);
    $acceptedInvitee = User::factory()->create(['email' => 'tenant-accepted@example.com']);
    $rewardInvitee = User::factory()->create(['email' => 'tenant-reward@example.com']);
    $program = $this->newProgram($ownerA);
    $pending = $this->newInvite($ownerA, $program, $referrer, $pendingInvitee->email);
    $acceptedCreated = $this->newInvite($ownerA, $program, $referrer, $acceptedInvitee->email);
    $accepted = $this->acceptInvite($ownerA, (string) $acceptedCreated->token, $acceptedInvitee, $acceptedInvitee->email);
    $rewardCreated = $this->newInvite($ownerA, $program, $referrer, $rewardInvitee->email);
    $rewardAccepted = $this->acceptInvite($ownerA, (string) $rewardCreated->token, $rewardInvitee, $rewardInvitee->email);
    $qualified = OwnerContext::withOwner($ownerA, fn () => QualifyReferral::run($rewardAccepted, 'registration:tenant-reward'));
    $reward = $qualified->rewards[0];

    expect(fn () => $this->acceptInvite($ownerB, (string) $pending->token, $pendingInvitee, $pendingInvitee->email))
        ->toThrow(ReferralInviteNotFoundException::class);
    expect(fn () => OwnerContext::withOwner($ownerB, fn () => QualifyReferral::run($accepted, 'registration:foreign')))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => OwnerContext::withOwner($ownerB, fn () => FulfillReferralReward::run($reward)))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => OwnerContext::withOwner($ownerB, fn () => app(ReferralProgramGuard::class)->invite($accepted)))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => OwnerContext::withOwner($ownerB, fn () => app(ReferralProgramGuard::class)->reward($reward)))
        ->toThrow(ModelNotFoundException::class);
});

it('requires a manual reference, fulfils only once, and returns a rewarded invite to qualified on reversal', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'manual@example.com']);
    $program = $this->newProgram($owner, ['referee_reward' => null]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:manual'));
    $reward = $qualified->rewards[0];

    $failed = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));

    expect($failed->status)->toBe(ReferralRewardStatus::Failed)
        ->and($failed->metadata['fulfillment_failure'])->toContain('external_reference');

    $firstFulfilment = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($failed, 'manual-receipt'));
    expect(fn () => OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($failed, 'different-receipt')))->toThrow(LogicException::class);
    $fulfilledAt = $firstFulfilment->fulfilled_at;
    $replay = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($firstFulfilment));

    expect($firstFulfilment->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($replay->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($replay->external_reference)->toBe('manual-receipt')
        ->and($replay->fulfilled_at->equalTo($fulfilledAt))->toBeTrue()
        ->and($accepted->fresh()->status)->toBe(ReferralInviteStatus::Rewarded)
        ->and($accepted->fresh()->rewarded_at)->not->toBeNull();

    $unclearedDemotion = $accepted->fresh();
    $unclearedDemotion->status = ReferralInviteStatus::Qualified;

    expect(fn () => $unclearedDemotion->save())
        ->toThrow(LogicException::class, 'must clear rewarded_at');

    $reversed = OwnerContext::withOwner($owner, fn (): ReferralReward => ReverseReferralReward::run($replay, 'fraud review'));

    expect($reversed->status)->toBe(ReferralRewardStatus::Reversed)
        ->and($reversed->reversed_at)->not->toBeNull()
        ->and($accepted->fresh()->status)->toBe(ReferralInviteStatus::Qualified)
        ->and($accepted->fresh()->rewarded_at)->toBeNull();
});

it('fulfils each referral side against its own role, recipient, and family', function (): void {
    $start = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'points-referral@example.com']);
    $staff = User::factory()->create();
    $recipientType = $referrer->getMorphClass();
    config()->set('rewards.outcomes', ['referral_qualified']);
    config()->set('rewards.recipient_types', [$recipientType]);

    $referralProgram = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'referral-share'],
        'referee_reward' => ['driver' => 'reward_points', 'points' => 20, 'family_key' => 'referee-join'],
    ]);
    $created = $this->newInvite($owner, $referralProgram, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:points-referral'),
    );
    $referrerReward = $qualified->rewards[0];
    $refereeReward = $qualified->rewards[1];
    $businessKey = 'referrals:qualified:' . $referrerReward->invite_id . ':referrer';
    $refereeBusinessKey = 'referrals:qualified:' . $refereeReward->invite_id . ':referee';

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact(
        $businessKey,
        (string) $referrer->getKey(),
        '2026-06-12T00:00:00Z',
        'referral_qualified',
        ['actorId' => (string) $invitee->getKey()],
    ));
    $reader->seed(RewardLedgerFixtures::fact(
        $refereeBusinessKey,
        (string) $referrer->getKey(),
        '2026-06-12T00:00:00Z',
        'referral_qualified',
        ['actorId' => (string) $invitee->getKey()],
    ));
    app()->instance(RewardSourceFactReader::class, $reader);

    [$rewardsProgram, $version] = OwnerContext::withOwner(
        $owner,
        fn (): array => RewardLedgerFixtures::seedVersionedProgram(
            'referral-points',
            RewardProgramMode::Points,
            ['eligibility' => ['outcomes' => ['referral_qualified']]],
            '2026-06-01T00:00:00Z',
            'referral-share',
        ),
    );
    OwnerContext::withOwner($owner, function () use ($rewardsProgram): void {
        TransitionRewardProgramStatusAction::run($rewardsProgram, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($rewardsProgram, RewardProgramStatus::Active);
    });

    $failed = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($referrerReward));

    expect($failed->status)->toBe(ReferralRewardStatus::Failed)
        ->and($failed->metadata['fulfillment_failure'])->toBe('The rewards points rail could not settle this side.')
        ->and(RewardAward::query()->count())->toBe(0);

    OwnerContext::withOwner($owner, function () use ($rewardsProgram, $version, $referrer, $invitee, $recipientType, $start): void {
        EnrollRewardMemberAction::run(
            (string) $rewardsProgram->getKey(),
            $recipientType,
            (string) $referrer->getKey(),
            (string) $version->getKey(),
            'member-portal',
            $start,
        );
        EnrollRewardMemberAction::run(
            (string) $rewardsProgram->getKey(),
            $recipientType,
            (string) $invitee->getKey(),
            (string) $version->getKey(),
            'member-portal',
            $start,
        );
    });

    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($failed));
    $referrerAward = RewardAward::query()
        ->where('source_business_key', $businessKey)
        ->where('recipient_type', $recipientType)
        ->where('recipient_id', $referrer->getKey())
        ->where('component', 'points')
        ->firstOrFail();

    expect($fulfilled->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and(RewardAward::query()->count())->toBe(1)
        ->and($referrerAward->beneficiary_role)->toBe(RewardBeneficiaryRole::Sharer)
        ->and($referrerAward->family_key)->toBe('referral-share')
        ->and($referrerAward->amount_snapshot['points'])->toBe(10);

    [$refereeProgram, $refereeVersion] = OwnerContext::withOwner(
        $owner,
        fn (): array => RewardLedgerFixtures::seedVersionedProgram(
            'referee-points',
            RewardProgramMode::Points,
            [
                'eligibility' => ['outcomes' => ['referral_qualified']],
                'components' => [['type' => 'points', 'points' => 15, 'unit' => 'pts']],
            ],
            '2026-06-01T00:00:00Z',
            'referee-join',
        ),
    );
    OwnerContext::withOwner($owner, function () use ($refereeProgram, $refereeVersion, $invitee, $recipientType, $start): void {
        TransitionRewardProgramStatusAction::run($refereeProgram, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($refereeProgram, RewardProgramStatus::Active);
        EnrollRewardMemberAction::run(
            (string) $refereeProgram->getKey(),
            $recipientType,
            (string) $invitee->getKey(),
            (string) $refereeVersion->getKey(),
            'member-portal',
            $start,
        );
    });

    $mismatched = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($refereeReward));

    expect($mismatched->status)->toBe(ReferralRewardStatus::Failed)
        ->and($mismatched->metadata['fulfillment_failure'])->toBe('The rewards points rail could not settle this side.')
        ->and(RewardAward::query()->where('source_business_key', $refereeBusinessKey)->count())->toBe(0);

    OwnerContext::withOwner($owner, function () use ($referrerAward, $staff, $start): void {
        TransitionRewardAwardAction::run($referrerAward, RewardAwardStatus::Approved, 'user', (string) $staff->getKey(), 'staff', 'approve', null, null, $start);
        TransitionRewardAwardAction::run($referrerAward, RewardAwardStatus::Fulfilled, 'user', (string) $staff->getKey(), 'staff', 'fulfil', null, null, $start);
    });

    $asOf = CarbonImmutable::now('UTC')->addMinute();
    $spendableBefore = OwnerContext::withOwner($owner, fn () => RewardPointLedger::balancesFor($recipientType, (string) $referrer->getKey(), 'referral-share', 'pts', $asOf));

    expect($spendableBefore->available)->toBe(10);

    $orphanCycle = RewardMilestoneCycle::create([
        'recipient_type' => $recipientType,
        'recipient_id' => (string) $referrer->getKey(),
        'family_key' => 'orphan-cycle-family',
        'program_id' => null,
        'milestone_key' => 'orphan-cycle-milestone',
        'window_start' => $start,
        'window_days' => 30,
        'target_count' => 2,
        'current_count' => 1,
        'reward_snapshot' => ['type' => 'points', 'points' => 10, 'unit' => 'pts'],
        'status' => RewardMilestoneStatus::Open,
    ]);
    $orphanContribution = RewardMilestoneContribution::create([
        'cycle_id' => (string) $orphanCycle->getKey(),
        'source_business_key' => $businessKey,
        'contributor_type' => $recipientType,
        'contributor_id' => (string) $referrer->getKey(),
        'contributor_role' => 'sharer',
        'outcome' => 'referral_qualified',
        'source_snapshot' => ['source_business_key' => $businessKey],
        'occurred_at' => $start,
        'contributed_at' => $start,
    ]);

    $throwingSweep = Mockery::mock(new ApplyRewardSourceCorrectionsAction);
    $throwingSweep->shouldReceive('handle')->andThrow(new RuntimeException('simulated sweep outage'));
    app()->instance(ApplyRewardSourceCorrectionsAction::class, $throwingSweep);

    expect(fn () => OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($fulfilled, 'host confirmed reversal')))
        ->toThrow(ReferralFulfillmentException::class, 'could not be driven');

    expect($fulfilled->fresh()->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($referrerAward->fresh()->status)->toBe(RewardAwardStatus::Fulfilled)
        ->and($fulfilled->fresh()->metadata['rewards_reversal'] ?? null)->toBeNull();

    app()->instance(ApplyRewardSourceCorrectionsAction::class, new ApplyRewardSourceCorrectionsAction);

    $reversed = OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($fulfilled, 'host confirmed reversal'));

    expect($reversed->status)->toBe(ReferralRewardStatus::Reversed)
        ->and($referrerAward->fresh()->status)->toBe(RewardAwardStatus::Reversed)
        ->and(RewardAward::query()
            ->where('source_business_key', $businessKey)
            ->whereIn('status', [RewardAwardStatus::Held, RewardAwardStatus::PendingReview, RewardAwardStatus::Approved, RewardAwardStatus::Fulfilled])
            ->exists())->toBeFalse()
        ->and(OwnerContext::withOwner($owner, fn () => RewardPointLedger::balancesFor($recipientType, (string) $referrer->getKey(), 'referral-share', 'pts', $asOf))->available)->toBe(0)
        ->and($reversed->metadata['rewards_reversal'])->toBe('verified_corrections_sweep')
        ->and($orphanContribution->fresh()->revoked_at)->toBeNull();
});

it('blocks the referral reversal when the rewards award cannot be reversed', function (): void {
    $start = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'points-blocked@example.com']);
    $staff = User::factory()->create();
    $recipientType = $referrer->getMorphClass();
    config()->set('rewards.outcomes', ['referral_qualified']);
    config()->set('rewards.recipient_types', [$recipientType]);

    $referralProgram = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'referral-share'],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $referralProgram, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:points-blocked'),
    );
    $reward = $qualified->rewards[0];
    $businessKey = 'referrals:qualified:' . $reward->invite_id . ':referrer';

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact(
        $businessKey,
        (string) $referrer->getKey(),
        '2026-06-12T00:00:00Z',
        'referral_qualified',
        ['actorId' => (string) $invitee->getKey()],
    ));
    app()->instance(RewardSourceFactReader::class, $reader);

    [$rewardsProgram, $version] = OwnerContext::withOwner(
        $owner,
        fn (): array => RewardLedgerFixtures::seedVersionedProgram(
            'referral-blocked',
            RewardProgramMode::Points,
            ['eligibility' => ['outcomes' => ['referral_qualified']]],
            '2026-06-01T00:00:00Z',
            'referral-share',
        ),
    );
    OwnerContext::withOwner($owner, function () use ($rewardsProgram, $version, $referrer, $recipientType, $start): void {
        TransitionRewardProgramStatusAction::run($rewardsProgram, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($rewardsProgram, RewardProgramStatus::Active);
        EnrollRewardMemberAction::run(
            (string) $rewardsProgram->getKey(),
            $recipientType,
            (string) $referrer->getKey(),
            (string) $version->getKey(),
            'member-portal',
            $start,
        );
    });

    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));

    expect($fulfilled->status)->toBe(ReferralRewardStatus::Fulfilled);

    $award = RewardAward::query()
        ->where('source_business_key', $businessKey)
        ->where('recipient_type', $recipientType)
        ->where('recipient_id', $referrer->getKey())
        ->where('component', 'points')
        ->firstOrFail();

    OwnerContext::withOwner($owner, function () use ($award, $staff, $start): void {
        TransitionRewardAwardAction::run($award, RewardAwardStatus::Approved, 'user', (string) $staff->getKey(), 'staff', 'approve', null, null, $start);
        TransitionRewardAwardAction::run($award, RewardAwardStatus::Fulfilled, 'user', (string) $staff->getKey(), 'staff', 'fulfil', null, null, $start);
    });

    OwnerContext::withOwner($owner, function () use ($award, $referrer, $recipientType, $start): void {
        ReserveRewardPointsAction::run(
            $recipientType,
            (string) $referrer->getKey(),
            $award->family_key,
            'pts',
            10,
            'rsv:referral-blocked-1',
            'hold',
            $start,
        );
        MarkRewardReservationSubmittedAction::run(
            'rsv:referral-blocked-1',
            RewardReservationSubmissionStatus::Sending->value,
            'ext-referral-blocked-1',
        );
    });

    expect(fn () => OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($fulfilled, 'fraud review')))
        ->toThrow(ReferralFulfillmentException::class);

    expect($fulfilled->fresh()->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($award->fresh()->status)->toBe(RewardAwardStatus::Fulfilled)
        ->and($award->fresh()->reversed_at)->toBeNull();
});

it('fulfils the referrer side only from the family-bound rewards program', function (): void {
    $start = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'points-family@example.com']);
    $recipientType = $referrer->getMorphClass();
    config()->set('rewards.outcomes', ['referral_qualified']);
    config()->set('rewards.recipient_types', [$recipientType]);

    $referralProgram = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'correct-family'],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $referralProgram, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:points-family'),
    );
    $referrerReward = $qualified->rewards[0];
    $businessKey = 'referrals:qualified:' . $referrerReward->invite_id . ':referrer';

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact(
        $businessKey,
        (string) $referrer->getKey(),
        '2026-06-12T00:00:00Z',
        'referral_qualified',
        ['actorId' => (string) $invitee->getKey()],
    ));
    app()->instance(RewardSourceFactReader::class, $reader);

    foreach (['wrong-family', 'correct-family'] as $family) {
        [$program, $version] = OwnerContext::withOwner(
            $owner,
            fn (): array => RewardLedgerFixtures::seedVersionedProgram(
                'family-' . $family,
                RewardProgramMode::Points,
                ['eligibility' => ['outcomes' => ['referral_qualified']]],
                '2026-06-01T00:00:00Z',
                $family,
            ),
        );
        OwnerContext::withOwner($owner, function () use ($program, $version, $referrer, $recipientType, $start): void {
            TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Ready);
            TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active);
            EnrollRewardMemberAction::run(
                (string) $program->getKey(),
                $recipientType,
                (string) $referrer->getKey(),
                (string) $version->getKey(),
                'member-portal',
                $start,
            );
        });
    }

    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($referrerReward));
    $awards = RewardAward::query()->where('source_business_key', $businessKey)->get();

    expect($fulfilled->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($awards)->toHaveCount(1)
        ->and($awards->first()->family_key)->toBe('correct-family')
        ->and($awards->first()->beneficiary_role)->toBe(RewardBeneficiaryRole::Sharer)
        ->and(RewardAward::query()->where('family_key', 'wrong-family')->count())->toBe(0);
});

it('keeps a global rewards program outside tenant referral fulfilment by default', function (): void {
    $start = CarbonImmutable::parse('2026-06-15T12:00:00Z');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'global-points@example.com']);
    $recipientType = $referrer->getMorphClass();

    expect(config('rewards.owner.include_global'))->toBeFalse();

    config()->set('rewards.outcomes', ['referral_qualified']);
    config()->set('rewards.recipient_types', [$recipientType]);

    $referralProgram = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'global-referral-points'],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $referralProgram, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:global-points'),
    );
    $reward = $qualified->rewards[0];
    $businessKey = 'referrals:qualified:' . $reward->invite_id . ':referrer';

    $reader = new FakeRewardSourceFactReader;
    $reader->seed(RewardLedgerFixtures::fact(
        $businessKey,
        (string) $referrer->getKey(),
        '2026-06-12T00:00:00Z',
        'referral_qualified',
        ['actorId' => (string) $invitee->getKey()],
    ));
    app()->instance(RewardSourceFactReader::class, $reader);

    [$globalProgram, $version] = OwnerContext::withOwner(
        null,
        fn (): array => RewardLedgerFixtures::seedVersionedProgram(
            'global-referral',
            RewardProgramMode::Points,
            ['eligibility' => ['outcomes' => ['referral_qualified']]],
            '2026-06-01T00:00:00Z',
            'global-referral-points',
        ),
    );
    OwnerContext::withOwner(null, function () use ($globalProgram, $version, $referrer, $recipientType, $start): void {
        TransitionRewardProgramStatusAction::run($globalProgram, RewardProgramStatus::Ready);
        TransitionRewardProgramStatusAction::run($globalProgram, RewardProgramStatus::Active);
        EnrollRewardMemberAction::run(
            (string) $globalProgram->getKey(),
            $recipientType,
            (string) $referrer->getKey(),
            (string) $version->getKey(),
            'member-portal',
            $start,
        );
    });

    $failed = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));

    expect($globalProgram->owner_type)->toBeNull()
        ->and($globalProgram->owner_id)->toBeNull()
        ->and($failed->status)->toBe(ReferralRewardStatus::Failed)
        ->and($failed->metadata['fulfillment_failure'])->toBe('The rewards points rail could not settle this side.')
        ->and(RewardAward::query()->where('source_business_key', $businessKey)->count())->toBe(0);
});

it('rejects differing points on a shared or missing rewards family', function (): void {
    $owner = $this->newOwner();

    expect(fn () => $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10],
        'referee_reward' => ['driver' => 'reward_points', 'points' => 20],
    ]))->toThrow(InvalidArgumentException::class, 'family_key');

    expect(fn () => $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'shared-family'],
        'referee_reward' => ['driver' => 'reward_points', 'points' => 20, 'family_key' => 'shared-family'],
    ]))->toThrow(InvalidArgumentException::class, 'family_key');

    $distinctFamilies = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10, 'family_key' => 'share-side'],
        'referee_reward' => ['driver' => 'reward_points', 'points' => 20, 'family_key' => 'join-side'],
    ]);

    expect($distinctFamilies->referrer_reward['family_key'])->toBe('share-side')
        ->and($distinctFamilies->referee_reward['family_key'])->toBe('join-side');

    $equalPoints = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'reward_points', 'points' => 10],
        'referee_reward' => ['driver' => 'reward_points', 'points' => 10],
    ]);

    expect($equalPoints->referee_reward['points'])->toBe(10);
});

it('accepts a points family slug and rejects family keys on other drivers', function (): void {
    $validator = app(ReferralRewardSpecValidator::class);

    $spec = $validator->validate(['driver' => 'reward_points', 'points' => 10, 'family_key' => 'referral-share']);

    expect($spec['family_key'])->toBe('referral-share');

    expect(fn (): ?array => $validator->validate(['driver' => 'manual', 'family_key' => 'referral-share']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ?array => $validator->validate(['driver' => 'voucher', 'voucher' => ['type' => 'credit', 'value' => 500], 'family_key' => 'referral-share']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ?array => $validator->validate(['driver' => 'reward_points', 'points' => 10, 'family_key' => 'Bad Slug']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ?array => $validator->validate(['driver' => 'reward_points', 'points' => 10, 'family_key' => '']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): ?array => $validator->validate(['driver' => 'reward_points', 'points' => 10, 'family_key' => str_repeat('a', 65)]))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects voucher specs that are not single-use or are mispriced', function (): void {
    $owner = $this->newOwner();

    $program = static fn (array $voucher): array => [
        'referrer_reward' => [
            'driver' => 'voucher',
            'amount_minor' => 2500,
            'currency' => 'MYR',
            'voucher' => $voucher,
        ],
        'referee_reward' => null,
    ];

    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 2500, 'usage_limit' => 5])))
        ->toThrow(InvalidArgumentException::class, 'single-use');
    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 2500, 'max_uses' => 2])))
        ->toThrow(InvalidArgumentException::class, 'single-use');
    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 2500, 'usage_limit_per_user' => 3])))
        ->toThrow(InvalidArgumentException::class, 'single-use');
    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 2500, 'max_uses_per_user' => 0])))
        ->toThrow(InvalidArgumentException::class, 'single-use');
    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 1000])))
        ->toThrow(InvalidArgumentException::class, 'amount_minor');
    expect(fn () => $this->newProgram($owner, $program(['type' => 'fixed', 'value' => 2500, 'metadata' => ['assignee' => ['type' => 'x', 'id' => 'y']]])))
        ->toThrow(InvalidArgumentException::class, 'assignee');

    $accepted = $this->newProgram($owner, $program(['type' => 'fixed', 'usage_limit' => 1, 'usage_limit_per_user' => 1]));

    expect($accepted->referrer_reward['voucher']['value'])->toBe(2500);
});

it('issues single-use beneficiary-bound vouchers and refuses foreign redemption', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'voucher-rail@example.com']);
    $program = $this->newProgram($owner, [
        'referrer_reward' => [
            'driver' => 'voucher',
            'amount_minor' => 2500,
            'currency' => 'MYR',
            'voucher' => ['type' => 'fixed'],
        ],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:voucher-rail'));
    $reward = $qualified->rewards[0];

    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));

    expect($fulfilled->status)->toBe(ReferralRewardStatus::Fulfilled);

    $code = (string) $fulfilled->external_reference;
    $voucher = Voucher::query()->where('code', $code)->firstOrFail();

    expect($voucher->usage_limit)->toBe(1)
        ->and($voucher->usage_limit_per_user)->toBe(1)
        ->and((int) $voucher->value)->toBe(2500)
        ->and($voucher->metadata['assignee']['type'])->toBe($referrer->getMorphClass())
        ->and($voucher->metadata['assignee']['id'])->toBe((string) $referrer->getKey());

    $replay = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($fulfilled));

    expect($replay->external_reference)->toBe($code)
        ->and(Voucher::query()->count())->toBe(1);

    $other = User::factory()->create();

    Auth::login($referrer);

    expect(ValidateVoucherCode::run($code, ['total' => 100000])->isValid)->toBeTrue();

    Auth::login($other);

    expect(ValidateVoucherCode::run($code, ['total' => 100000])->isValid)->toBeFalse();

    expect(fn () => RecordVoucherUsage::run($code, Money::MYR(2500), redeemedBy: EloquentRecordReference::fromModel($other)))
        ->toThrow(InvalidVoucherException::class);
});

it('authorizes affiliates policies only for the exact pending referral reward', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'affiliate-policy@example.com']);
    $program = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'affiliate_cash', 'amount_minor' => 1250, 'currency' => 'MYR'],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:affiliate-policy'));
    $reward = $qualified->rewards[0];
    $affiliateModel = new Affiliate;
    $recipient = new AwardRecipient('fixture-affiliate', $affiliateModel->getMorphClass(), (string) $affiliateModel->getConnection()->getName(), null, null);
    $resolver = new class($recipient) implements ReferralAffiliateResolver
    {
        public function __construct(private readonly AwardRecipient $affiliate) {}

        public function resolve(ReferralRewardContext $reward): ?AwardRecipient
        {
            return $this->affiliate;
        }
    };
    $policy = new ReferralAffiliateAwardPolicy(app(ReferralProgramGuard::class), $resolver);
    $key = 'referrals:award:' . $reward->invite_id . ':referrer';
    $proposal = new AffiliateAwardProposal($key, 1250, 'MYR', ReferralRewardStatus::class, 'registration:affiliate-policy', (string) $reward->invite_id);

    $decision = OwnerContext::withOwner($owner, fn (): AffiliateAwardDecision => $policy->decide($recipient, $proposal));
    $wrongAmount = OwnerContext::withOwner($owner, fn (): AffiliateAwardDecision => $policy->decide(
        $recipient,
        new AffiliateAwardProposal($key, 1300, 'MYR', ReferralRewardStatus::class, 'registration:affiliate-policy', (string) $reward->invite_id),
    ));

    $forgedRecipient = new AwardRecipient(
        $recipient->id,
        $recipient->morphType,
        $recipient->connectionName,
        $owner->getMorphClass(),
        (string) $owner->getKey(),
    );
    $wrongOwner = OwnerContext::withOwner($owner, fn (): AffiliateAwardDecision => $policy->decide($forgedRecipient, $proposal));

    expect($wrongOwner->authorized)->toBeFalse()
        ->and($decision->authorized)->toBeTrue()
        ->and($decision->policyMinMinor)->toBe(1250)
        ->and($decision->policyMaxMinor)->toBe(1250)
        ->and($wrongAmount->authorized)->toBeFalse();
});

it('delegates fulfilment and reversal to the bound rail only once', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'fake-rail@example.com']);
    $program = $this->newProgram($owner, ['referee_reward' => null]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:fake-rail'));
    $rail = new class implements ReferralRewardFulfillment
    {
        public int $fulfilCalls = 0;

        public int $reverseCalls = 0;

        public function fulfill(ReferralRewardContext $reward): ReferralFulfillmentResult
        {
            $this->fulfilCalls++;

            return ReferralFulfillmentResult::fulfilled('fake-rail-reference');
        }

        public function reverse(ReferralRewardContext $reward, string $reason): ReferralFulfillmentResult
        {
            $this->reverseCalls++;

            return ReferralFulfillmentResult::fulfilled($reward->externalReference);
        }
    };
    app()->instance(ReferralRewardFulfillment::class, $rail);

    $reward = $qualified->rewards[0];
    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));
    $fulfilledReplay = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($fulfilled));
    $reversed = OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($fulfilledReplay, 'host confirmed reversal'));
    $reversedReplay = OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($reversed, 'host confirmed reversal'));

    expect($rail->fulfilCalls)->toBe(1)
        ->and($rail->reverseCalls)->toBe(1)
        ->and($fulfilledReplay->external_reference)->toBe('fake-rail-reference')
        ->and($reversedReplay->status)->toBe(ReferralRewardStatus::Reversed);
});

it('expires due invites across tenants when referral owner scoping is disabled', function (): void {
    $start = CarbonImmutable::parse('2026-04-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);

    $ownerA = $this->newOwner();
    $ownerB = $this->newOwner();
    $referrer = User::factory()->create();
    $programA = $this->newProgram($ownerA, ['invite_expiry_days' => 1]);
    $programB = $this->newProgram($ownerB, ['invite_expiry_days' => 1]);
    $inviteA = $this->newInvite($ownerA, $programA, $referrer, 'owner-disabled-a@example.com')->invite;
    $inviteB = $this->newInvite($ownerB, $programB, $referrer, 'owner-disabled-b@example.com')->invite;

    CarbonImmutable::setTestNow($start->addDays(2));
    config(['referrals.owner.enabled' => false]);
    Model::clearBootedModels();

    $exitCode = Artisan::call('referrals:expire-invites');

    expect($exitCode)->toBe(0)
        ->and($inviteA->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($inviteB->fresh()->status)->toBe(ReferralInviteStatus::Expired);
});

/**
 * Builds a global (platform-owned) program with one invite under the
 * explicit-global context, mirroring the tenant helpers.
 */
function globalReferralProgram(string $slug): ReferralProgram
{
    return OwnerContext::withOwner(null, fn (): ReferralProgram => CreateReferralProgram::run([
        'name' => 'Global referral',
        'slug' => $slug,
        'status' => 'active',
        'qualifier_outcome' => 'first_registration',
        'currency' => 'MYR',
        'referrer_reward' => ['driver' => 'manual'],
        'referee_reward' => ['driver' => 'manual'],
    ]));
}

function globalReferralInvite(ReferralProgram $program, User $referrer, string $inviteeEmail): ReferralInviteCreationResult
{
    return OwnerContext::withOwner(null, fn (): ReferralInviteCreationResult => CreateReferralInvite::run($program, $referrer, $inviteeEmail));
}

it('refuses tenant writes on global programs while global reads stay visible', function (): void {
    config(['referrals.owner.include_global' => true]);

    $tenant = $this->newOwner();
    $referrer = User::factory()->create();
    $qualifiedInvitee = User::factory()->create(['email' => 'global-qualifies@example.com']);
    $revocableInvitee = User::factory()->create(['email' => 'global-revokes@example.com']);
    $suffix = bin2hex(random_bytes(4));

    $program = globalReferralProgram('global-write-' . $suffix);

    $qualifiedCreated = globalReferralInvite($program, $referrer, $qualifiedInvitee->email);
    $qualified = OwnerContext::withOwner(null, fn (): ReferralInvite => AcceptReferralInvite::run((string) $qualifiedCreated->token, $qualifiedInvitee, $qualifiedInvitee->email));
    $qualified = OwnerContext::withOwner(null, fn (): array => QualifyReferral::run($qualified, 'registration:global-write-' . $suffix)->rewards);
    $reward = $qualified[0];

    $revocableCreated = globalReferralInvite($program, $referrer, $revocableInvitee->email);
    $revocable = OwnerContext::withOwner(null, fn (): ReferralInvite => AcceptReferralInvite::run((string) $revocableCreated->token, $revocableInvitee, $revocableInvitee->email));

    OwnerContext::withOwner($tenant, function () use ($program): void {
        expect(ReferralProgram::query()->whereKey($program->getKey())->exists())->toBeTrue();
    });

    OwnerContext::withOwner($tenant, function () use ($reward, $revocable): void {
        expect(fn () => FulfillReferralReward::run($reward))->toThrow(AuthorizationException::class);
        expect(fn () => RevokeReferralInvite::run($revocable))->toThrow(AuthorizationException::class);
    });

    expect($reward->fresh()->status)->toBe(ReferralRewardStatus::Pending)
        ->and($revocable->fresh()->status)->toBe(ReferralInviteStatus::Accepted);

    OwnerContext::withOwner(null, fn () => FulfillReferralReward::run($reward, 'global-receipt-1'));
    OwnerContext::withOwner(null, fn () => RevokeReferralInvite::run($revocable));

    expect($reward->fresh()->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($revocable->fresh()->status)->toBe(ReferralInviteStatus::Revoked);
});

it('expires due invites per owner across tenants and the global program', function (): void {
    $start = CarbonImmutable::parse('2026-05-01 12:00:00 UTC');
    $horizon = $start->addDays(2);
    CarbonImmutable::setTestNow($start);

    $ownerA = $this->newOwner();
    $ownerB = $this->newOwner();
    $referrer = User::factory()->create();

    $seedPair = static function (?User $owner, string $label, string $dueEmail, string $futureEmail) use ($referrer): array {
        $attributes = static fn (int $days): array => [
            'name' => $label . ' referral',
            'slug' => $label . '-' . $days . '-' . bin2hex(random_bytes(3)),
            'status' => 'active',
            'qualifier_outcome' => 'first_registration',
            'invite_expiry_days' => $days,
            'currency' => 'MYR',
            'referrer_reward' => ['driver' => 'manual'],
            'referee_reward' => ['driver' => 'manual'],
        ];

        $due = OwnerContext::withOwner(
            $owner,
            static fn (): ReferralInviteCreationResult => CreateReferralInvite::run(
                CreateReferralProgram::run($attributes(1)),
                $referrer,
                $dueEmail,
            ),
        );

        $future = OwnerContext::withOwner(
            $owner,
            static fn (): ReferralInviteCreationResult => CreateReferralInvite::run(
                CreateReferralProgram::run($attributes(30)),
                $referrer,
                $futureEmail,
            ),
        );

        return [$due, $future];
    };

    [$dueA, $futureA] = $seedPair($ownerA, 'expire-a', 'expire-a-due@example.com', 'expire-a-future@example.com');

    [$dueB, $futureB] = $seedPair($ownerB, 'expire-b', 'expire-b-due@example.com', 'expire-b-future@example.com');

    [$dueGlobal, $futureGlobal] = $seedPair(null, 'expire-g', 'expire-g-due@example.com', 'expire-g-future@example.com');

    CarbonImmutable::setTestNow($horizon);

    $exitCode = Artisan::call('referrals:expire-invites');

    expect($exitCode)->toBe(0)
        ->and($dueA->invite->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($futureA->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending)
        ->and($dueB->invite->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($futureB->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending)
        ->and($dueGlobal->invite->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($futureGlobal->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
});

it('suppresses include_global inside every per-owner expire pass', function (): void {
    $start = CarbonImmutable::parse('2026-05-01 12:00:00 UTC');
    $horizon = $start->addDays(2);
    CarbonImmutable::setTestNow($start);

    config(['referrals.owner.include_global' => true]);

    $owner = $this->newOwner();
    $referrer = User::factory()->create();

    $seedDueInvite = static function (?User $owner, string $label, string $email) use ($referrer): ReferralInvite {
        return OwnerContext::withOwner(
            $owner,
            static fn (): ReferralInviteCreationResult => CreateReferralInvite::run(
                CreateReferralProgram::run([
                    'name' => $label . ' referral',
                    'slug' => $label . '-' . bin2hex(random_bytes(3)),
                    'status' => 'active',
                    'qualifier_outcome' => 'first_registration',
                    'invite_expiry_days' => 1,
                    'currency' => 'MYR',
                    'referrer_reward' => ['driver' => 'manual'],
                    'referee_reward' => ['driver' => 'manual'],
                ]),
                $referrer,
                $email,
            ),
        )->invite;
    };

    $tenantInvite = $seedDueInvite($owner, 'expire-scope-tenant', 'expire-scope-tenant@example.com');
    $globalInvite = $seedDueInvite(null, 'expire-scope-global', 'expire-scope-global@example.com');

    $suppressionWhileExpiring = [];

    ReferralInvite::updating(function () use (&$suppressionWhileExpiring): void {
        $suppressionWhileExpiring[] = OwnerScopeOverride::suppressIncludeGlobal();
    });

    CarbonImmutable::setTestNow($horizon);

    $exitCode = Artisan::call('referrals:expire-invites');

    expect($exitCode)->toBe(0)
        ->and($tenantInvite->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($globalInvite->fresh()->status)->toBe(ReferralInviteStatus::Expired)
        ->and($suppressionWhileExpiring)->toHaveCount(2)
        ->and(array_filter($suppressionWhileExpiring, static fn (bool $suppressed): bool => ! $suppressed))->toBeEmpty();

    // The host's config is untouched: suppression is request-scoped, not a
    // config flip that an Octane worker could leak into the next request.
    expect(config('referrals.owner.include_global'))->toBeTrue();
});

it('stores only the invite token hash and encrypts the addressed contact', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, ' Stored@Example.com ');
    $persisted = DB::table('referral_invites')->where('id', $created->invite->getKey())->first();
    $normalizedContact = app(ReferralContactNormalizer::class)->normalize(' Stored@Example.com ');

    expect($created->token)->toBeString()
        ->and($persisted->token_hash)->not->toBe($created->token)
        ->and($persisted->token_hash)->toBe(hash('sha256', $created->token))
        ->and($persisted->invitee_contact_encrypted)->not->toBe($normalizedContact)
        ->and($created->invite->getAttribute('invitee_contact_encrypted'))->toBe($normalizedContact);
});

it('keeps free-text qualifiers by default and validates configured qualifiers on create and edit', function (): void {
    $program = OwnerContext::withOwner(null, fn (): ReferralProgram => CreateReferralProgram::run([
        'name' => 'Custom qualifier program',
        'slug' => 'custom-qualifier-' . Str::lower(Str::random(8)),
        'qualifier_outcome' => 'custom_host_outcome',
        'currency' => 'MYR',
    ]));

    expect($program->qualifier_outcome)->toBe('custom_host_outcome');

    config()->set('referrals.qualifier_outcomes', [
        'first_accepted_registration_or_staff_verified_checkin',
    ]);

    $createException = null;

    try {
        OwnerContext::withOwner(null, fn (): ReferralProgram => CreateReferralProgram::run([
            'name' => 'Rejected qualifier program',
            'slug' => 'rejected-qualifier-' . Str::lower(Str::random(8)),
            'qualifier_outcome' => 'custom_host_outcome',
            'currency' => 'MYR',
        ]));
    } catch (ReferralProgramAttributeException $exception) {
        $createException = $exception;
    }

    $updateException = null;

    try {
        OwnerContext::withOwner(null, fn (): ReferralProgram => UpdateReferralProgram::run(
            $program,
            ['qualifier_outcome' => 'custom_host_outcome'],
        ));
    } catch (ReferralProgramAttributeException $exception) {
        $updateException = $exception;
    }

    expect($createException)->toBeInstanceOf(ReferralProgramAttributeException::class)
        ->and($createException->attribute)->toBe('qualifier_outcome')
        ->and($createException->getMessage())->toBe('Referral program qualifier outcome is not allowed.')
        ->and($updateException)->toBeInstanceOf(ReferralProgramAttributeException::class)
        ->and($updateException->attribute)->toBe('qualifier_outcome')
        ->and($updateException->getMessage())->toBe('Referral program qualifier outcome is not allowed.');
});

it('reports the legacy qualifier field when an allowlist blocks unrelated edits', function (): void {
    $program = OwnerContext::withOwner(null, fn (): ReferralProgram => CreateReferralProgram::run([
        'name' => 'Legacy qualifier program',
        'slug' => 'legacy-qualifier-' . Str::lower(Str::random(8)),
        'qualifier_outcome' => 'custom_host_outcome',
        'currency' => 'MYR',
    ]));

    config()->set('referrals.qualifier_outcomes', ['first_accepted_registration_or_staff_verified_checkin']);

    $exception = null;

    try {
        OwnerContext::withOwner(null, fn (): ReferralProgram => UpdateReferralProgram::run(
            $program,
            ['name' => 'Renamed legacy qualifier program'],
        ));
    } catch (ReferralProgramAttributeException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ReferralProgramAttributeException::class)
        ->and($exception->attribute)->toBe('qualifier_outcome')
        ->and($exception->getMessage())->toBe('Referral program qualifier outcome is not allowed.')
        ->and($program->fresh()->name)->toBe('Legacy qualifier program');
});

it('rejects an invalid program edit and leaves the stored program unchanged', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner, [
        'currency' => 'MYR',
        'starts_at' => '2026-01-01T00:00:00Z',
        'ends_at' => '2026-02-01T00:00:00Z',
    ]);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $owner,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['currency' => '!!!']),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $owner,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['name' => '!!!']),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $owner,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['ends_at' => '2026-01-01T00:00:00Z']),
    ))->toThrow(InvalidArgumentException::class);

    $stored = $program->fresh();

    expect($stored->currency)->toBe('MYR')
        ->and($stored->name)->toBe('Member referral')
        ->and($stored->ends_at?->equalTo(CarbonImmutable::parse('2026-02-01T00:00:00Z')))->toBeTrue();
});

it('refuses to reactivate an archived program or rewrite its owner through the update action', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner, ['status' => 'archived']);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $owner,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['status' => 'active']),
    ))->toThrow(InvalidArgumentException::class);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $owner,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['owner_id' => 'foreign-owner']),
    ))->toThrow(InvalidArgumentException::class);

    expect($program->fresh()->status)->toBe(ReferralProgramStatus::Archived)
        ->and($program->fresh()->owner_id)->toBe($owner->getKey());
});

it('applies a valid program edit through the core update action', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner, [
        'name' => 'Member referral',
        'slug' => 'custom-member-slug',
        'invite_expiry_days' => 7,
        'metadata' => ['channel' => 'email'],
    ]);

    $partial = OwnerContext::withOwner($owner, fn (): ReferralProgram => UpdateReferralProgram::run($program, [
        'invite_expiry_days' => 21,
        'ends_at' => '2027-01-01T00:00:00Z',
        'metadata' => ['channel' => 'sms'],
    ]));

    expect($partial->slug)->toBe('custom-member-slug')
        ->and($partial->name)->toBe('Member referral')
        ->and($partial->invite_expiry_days)->toBe(21)
        ->and($partial->currency)->toBe('MYR')
        ->and($partial->metadata)->toBe(['channel' => 'sms'])
        ->and($partial->starts_at)->toBeNull()
        ->and($partial->ends_at?->equalTo(CarbonImmutable::parse('2027-01-01T00:00:00Z')))->toBeTrue();

    $metadataPreserved = OwnerContext::withOwner($owner, fn (): ReferralProgram => UpdateReferralProgram::run($partial, [
        'max_invites_per_referrer' => 5,
    ]));

    expect($metadataPreserved->metadata)->toBe(['channel' => 'sms'])
        ->and($metadataPreserved->ends_at?->equalTo(CarbonImmutable::parse('2027-01-01T00:00:00Z')))->toBeTrue();

    $metadataCleared = OwnerContext::withOwner($owner, fn (): ReferralProgram => UpdateReferralProgram::run($metadataPreserved, [
        'metadata' => null,
    ]));

    expect($metadataCleared->metadata)->toBeNull();

    $renamed = OwnerContext::withOwner($owner, fn (): ReferralProgram => UpdateReferralProgram::run($metadataCleared, [
        'name' => 'Member referral v2',
    ]));

    expect($renamed->name)->toBe('Member referral v2')
        ->and($renamed->slug)->toBe('member-referral-v2')
        ->and($renamed->metadata)->toBeNull();
});

it('does not rewrite qualified reward specs when a program reward is edited', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'frozen-edit@example.com']);
    $program = $this->newProgram($owner, [
        'referrer_reward' => ['driver' => 'manual', 'amount_minor' => 500, 'currency' => 'MYR'],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner(
        $owner,
        fn () => QualifyReferral::run($accepted, 'registration:frozen-edit'),
    );
    $reward = $qualified->rewards[0];
    $frozenSpec = $reward->spec;

    $updated = OwnerContext::withOwner($owner, fn (): ReferralProgram => UpdateReferralProgram::run($program, [
        'referrer_reward' => ['driver' => 'manual', 'amount_minor' => 1500, 'currency' => 'MYR'],
    ]));

    expect($updated->referrer_reward['amount_minor'])->toBe(1500)
        ->and($reward->fresh()->spec)->toEqual($frozenSpec)
        ->and($reward->fresh()->spec['amount_minor'])->toBe(500);
});

it('prevents another owner from updating a referral program', function (): void {
    $ownerA = $this->newOwner();
    $ownerB = $this->newOwner();
    $program = $this->newProgram($ownerA);

    expect(fn (): ReferralProgram => OwnerContext::withOwner(
        $ownerB,
        fn (): ReferralProgram => UpdateReferralProgram::run($program, ['name' => 'Hijacked referral']),
    ))->toThrow(AuthorizationException::class);

    expect($program->fresh()->name)->toBe('Member referral');
});

it('rejects configured non-default owner columns and status in an update payload', function (): void {
    config()->set('referrals.owner.owner_type_column', 'tenant_kind');
    config()->set('referrals.owner.owner_id_column', 'tenant_key');

    $normalizer = app(ReferralProgramAttributeNormalizer::class);
    $attributes = static fn (array $extra): array => array_replace([
        'name' => 'Member referral',
        'slug' => 'member-referral',
        'qualifier_outcome' => 'first_registration',
        'currency' => 'MYR',
    ], $extra);

    expect(fn (): array => $normalizer->normalize($attributes(['tenant_key' => 'foreign']), forUpdate: true))
        ->toThrow(InvalidArgumentException::class, 'tenant_key');
    expect(fn (): array => $normalizer->normalize($attributes(['tenant_kind' => 'tenant']), forUpdate: true))
        ->toThrow(InvalidArgumentException::class, 'tenant_kind');
    expect(fn (): array => $normalizer->normalize($attributes(['owner_id' => 'foreign']), forUpdate: true))
        ->toThrow(InvalidArgumentException::class, 'owner_id');
    expect(fn (): array => $normalizer->normalize($attributes(['status' => 'active']), forUpdate: true))
        ->toThrow(InvalidArgumentException::class, 'status');

    $created = $normalizer->normalize($attributes(['status' => 'active']));

    expect($created['status'])->toBe(ReferralProgramStatus::Active);
});

it('locks program lifecycle transitions and rejects stale or illegal transitions', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner);
    $action = app(TransitionReferralProgramStatus::class);

    OwnerContext::withOwner($owner, function () use ($program, $action): void {
        $active = $program->fresh();
        expect($active->status)->toBe(ReferralProgramStatus::Active);
        $paused = $action->handle($active->id, ReferralProgramStatus::Paused, ReferralProgramStatus::Active);
        expect($paused->status)->toBe(ReferralProgramStatus::Paused);
        expect(fn () => $action->handle($active->id, ReferralProgramStatus::Archived, ReferralProgramStatus::Active))
            ->toThrow(LogicException::class);
        $archived = $action->handle($paused->id, ReferralProgramStatus::Archived, ReferralProgramStatus::Paused);
        expect($archived->status)->toBe(ReferralProgramStatus::Archived);
        expect(fn () => $action->handle($archived->id, ReferralProgramStatus::Active, ReferralProgramStatus::Archived))
            ->toThrow(LogicException::class);
    });
});

it('does not expire an already qualified invite when its original claim deadline passes', function (): void {
    $start = CarbonImmutable::parse('2026-02-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'qualified-before-expiry@example.com']);
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:qualified-before-expiry'));

    CarbonImmutable::setTestNow($start->addDays(2));

    $reissued = $this->newInvite($owner, $program, $referrer, $invitee->email);
    expect($reissued->invite->id)->toBe($qualified->invite->id)
        ->and($reissued->invite->status)->toBe(ReferralInviteStatus::Qualified)
        ->and($reissued->token)->toBeNull();
});

it('rejects voucher ownership overrides and freezes the voucher currency', function (): void {
    $validator = app(ReferralRewardSpecValidator::class);
    $spec = ['driver' => 'voucher', 'voucher' => ['type' => 'fixed', 'value' => 500]];
    expect($validator->validate($spec, 'MYR')['currency'])->toBe('MYR');

    $forged = $spec;
    $forged['voucher']['owner_id'] = 'another-owner';
    expect(fn () => $validator->validate($forged, 'MYR'))->toThrow(InvalidArgumentException::class);

    $mismatch = $spec;
    $mismatch['currency'] = 'MYR';
    $mismatch['voucher']['currency'] = 'USD';
    expect(fn () => $validator->validate($mismatch, 'MYR'))->toThrow(InvalidArgumentException::class);
});

it('deletes program and invite dependents without database cascades', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner, ['referee_reward' => null]);
    $invite = ReferralInvite::factory()->create(['program_id' => $program->getKey()]);
    $reward = ReferralReward::factory()->create([
        'invite_id' => $invite->getKey(),
        'program_id' => $program->getKey(),
        'idempotency_key' => hash('sha256', 'delete-cascade-' . $invite->getKey()),
    ]);

    OwnerContext::withOwner($owner, fn () => $program->delete());

    expect(ReferralInvite::query()->whereKey($invite->getKey())->exists())->toBeFalse()
        ->and(ReferralReward::query()->whereKey($reward->getKey())->exists())->toBeFalse();

    $secondProgram = $this->newProgram($owner, ['referee_reward' => null]);
    $secondInvite = ReferralInvite::factory()->create(['program_id' => $secondProgram->getKey()]);
    $secondReward = ReferralReward::factory()->create([
        'invite_id' => $secondInvite->getKey(),
        'program_id' => $secondProgram->getKey(),
        'idempotency_key' => hash('sha256', 'delete-invite-' . $secondInvite->getKey()),
    ]);

    $secondInvite->delete();

    expect(ReferralReward::query()->whereKey($secondReward->getKey())->exists())->toBeFalse();
});

it('rejects a reward whose invite belongs to another program', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner);
    $otherProgram = $this->newProgram($owner);
    $invite = ReferralInvite::factory()->create(['program_id' => $program->getKey()]);

    expect(fn (): ReferralReward => ReferralReward::factory()->create([
        'invite_id' => $invite->getKey(),
        'program_id' => $otherProgram->getKey(),
        'idempotency_key' => hash('sha256', 'mismatched-program-' . $invite->getKey()),
    ]))->toThrow(LogicException::class, 'invite program');
});

it('skips stale owners while expiring invites', function (): void {
    $start = CarbonImmutable::parse('2026-07-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $invite = $this->newInvite($owner, $program, $referrer, 'stale-owner@example.com')->invite;
    $owner->delete();

    CarbonImmutable::setTestNow($start->addDays(2));

    expect(Artisan::call('referrals:expire-invites'))->toBe(0)
        ->and($invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
});

it('keeps voucher replay and reversal inside the reward owner when include-global is enabled', function (): void {
    config(['vouchers.owner.enabled' => true, 'vouchers.owner.include_global' => true]);

    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'voucher-owner-bound@example.com']);
    $program = $this->newProgram($owner, [
        'referrer_reward' => [
            'driver' => 'voucher',
            'amount_minor' => 2500,
            'currency' => 'MYR',
            'voucher' => ['type' => 'fixed'],
        ],
        'referee_reward' => null,
    ]);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);
    $qualified = OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'registration:voucher-owner-bound'));
    $reward = $qualified->rewards[0];
    $code = 'REF' . mb_strtoupper(mb_substr(hash('sha256', $reward->idempotency_key), 0, 24));
    $marker = 'referrals_reward_idempotency_key';

    $globalVoucher = OwnerContext::withOwner(null, fn () => Voucher::create([
        'code' => $code,
        'name' => 'Global collision',
        'type' => 'fixed',
        'value' => 2500,
        'currency' => 'MYR',
        'usage_limit' => 1,
        'usage_limit_per_user' => 1,
        'status' => Active::class,
        'metadata' => [
            $marker => $reward->idempotency_key,
            'assignee' => ['type' => $referrer->getMorphClass(), 'id' => (string) $referrer->getKey()],
        ],
    ]));

    $context = OwnerContext::withOwner($owner, fn (): ReferralRewardContext => ReferralRewardContextMapper::map($reward, $qualified->invite->qualification_business_key));
    $otherOwner = $this->newOwner();
    $issued = OwnerContext::withOwner($otherOwner, fn (): ReferralFulfillmentResult => app(VouchersReferralFulfillment::class)->fulfill($context));

    expect($issued->success)->toBeTrue()
        ->and(Voucher::query()->withoutOwnerScope()->where('code', $code)->where('owner_id', $otherOwner->getKey())->exists())->toBeFalse();

    $fulfilled = OwnerContext::withOwner($owner, fn () => FulfillReferralReward::run($reward));

    expect($fulfilled->status)->toBe(ReferralRewardStatus::Fulfilled)
        ->and($fulfilled->external_reference)->toBe($code)
        ->and(Voucher::query()->withoutOwnerScope()->where('code', $code)->count())->toBe(2);

    $ownerVoucher = Voucher::query()->withoutOwnerScope()
        ->where('code', $code)
        ->where('owner_id', $owner->getKey())
        ->firstOrFail();

    $reversed = OwnerContext::withOwner($owner, fn () => ReverseReferralReward::run($fulfilled, 'owner-bound reversal'));

    expect($reversed->status)->toBe(ReferralRewardStatus::Reversed)
        ->and($ownerVoucher->fresh()->isActive())->toBeFalse()
        ->and($globalVoucher->fresh()->isActive())->toBeTrue();
});

it('does not issue or accept referral invitations when persistence is vetoed', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'veto-referral@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);

    ReferralInvite::saving(static fn (): bool => false);

    expect(fn () => $this->newInvite($owner, $program, $referrer, 'another-veto@example.com'))
        ->toThrow(LogicException::class, 'Referral invite creation was cancelled.')
        ->and(fn () => $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email))
        ->toThrow(LogicException::class, 'Referral invite acceptance was cancelled.')
        ->and($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
});

it('rolls back all qualification rewards when an invite update is vetoed', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create();
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $accepted = $this->acceptInvite($owner, (string) $created->token, $invitee, $invitee->email);

    ReferralInvite::saving(static fn (): bool => false);

    expect(fn () => OwnerContext::withOwner($owner, fn () => QualifyReferral::run($accepted, 'veto-qualification')))
        ->toThrow(LogicException::class, 'Referral invite persistence was cancelled.');

    OwnerContext::withOwner($owner, function () use ($accepted): void {
        expect($accepted->fresh()->status)->toBe(ReferralInviteStatus::Accepted)
            ->and($accepted->rewards()->count())->toBe(0);
    });
});

it('does not count an invite expiry when persistence is cancelled', function (): void {
    $start = CarbonImmutable::parse('2026-03-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $invite = $this->newInvite($owner, $program, $referrer, 'expiry-cancelled@example.com')->invite;

    ReferralInvite::saving(static fn (ReferralInvite $record): ?bool => $record->status === ReferralInviteStatus::Expired ? false : null);

    try {
        expect(fn () => app(ExpireReferralInvites::class)->handle($start->addDays(2)))
            ->toThrow(RuntimeException::class, 'Referral invite expiry was cancelled.');

        expect($invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
    } finally {
        ReferralInvite::flushEventListeners();
        ReferralInvite::clearBootedModels();
    }
});

it('rejects malformed referral identifiers before querying UUID columns', function (): void {
    $guard = app(ReferralProgramGuard::class);

    expect(fn () => $guard->program('invalid-uuid'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $guard->invite('invalid-uuid'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $guard->reward('invalid-uuid'))->toThrow(ModelNotFoundException::class);
});

it('rejects cancelled referral program writes without returning unpersisted state', function (): void {
    $owner = $this->newOwner();
    $program = $this->newProgram($owner);
    $originalName = $program->name;

    ReferralProgram::saving(static fn (): bool => false);

    try {
        expect(fn () => $this->newProgram($owner, ['slug' => 'cancelled-program']))
            ->toThrow(LogicException::class, 'Referral program creation was cancelled.');

        OwnerContext::withOwner($owner, function () use ($program, $originalName): void {
            expect(fn () => UpdateReferralProgram::run($program, ['name' => 'Cancelled update']))
                ->toThrow(LogicException::class, 'Referral program update was cancelled.');

            expect(fn () => app(TransitionReferralProgramStatus::class)->handle($program->id, ReferralProgramStatus::Paused, ReferralProgramStatus::Active))
                ->toThrow(LogicException::class, 'Referral program transition was cancelled.');

            expect($program->fresh()->name)->toBe($originalName)
                ->and($program->fresh()->status)->toBe(ReferralProgramStatus::Active)
                ->and(ReferralProgram::query()->where('slug', 'cancelled-program')->exists())->toBeFalse();
        });
    } finally {
        ReferralProgram::flushEventListeners();
        ReferralProgram::clearBootedModels();
    }
});

it('requires a current verified contact for both direct and landing acceptance', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'verified-referral@example.test']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $token = (string) $created->token;
    $stale = $invitee->fresh();
    $invitee->forceFill(['email_verified_at' => null])->save();

    OwnerContext::withOwner($owner, function () use ($stale, $token): void {
        expect(fn () => AcceptReferralInvite::run($token, $stale, $stale->email))
            ->toThrow(ReferralInviteNotFoundException::class)
            ->and(app(ResolveReferralInviteLandingAction::class)->handle($token, $stale)->outcome)
            ->toBe(ReferralInviteLandingOutcome::NoVerifiedContact);
    });

    $invitee->forceFill(['email' => 'changed-referral@example.test', 'email_verified_at' => now()])->save();

    expect(fn () => $this->acceptInvite($owner, $token, $stale, $stale->email))
        ->toThrow(ReferralInviteNotFoundException::class)
        ->and($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);

    $invitee->forceFill(['email' => $stale->email])->save();

    expect(OwnerContext::withOwner($owner, fn () => app(ResolveReferralInviteLandingAction::class)->handle($token, $invitee)->outcome))
        ->toBe(ReferralInviteLandingOutcome::Accepted);
});

it('rejects acceptance after the program becomes inactive', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create();
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
    $token = (string) $created->token;
    OwnerContext::withOwner($owner, fn () => $program->update(['status' => 'archived']));

    expect(fn () => $this->acceptInvite($owner, $token, $invitee, $invitee->email))
        ->toThrow(ReferralInviteNotFoundException::class)
        ->and(OwnerContext::withOwner($owner, fn () => app(ResolveReferralInviteLandingAction::class)->handle($token, $invitee)->outcome))
        ->toBe(ReferralInviteLandingOutcome::ProgramInactive)
        ->and($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Pending);
});

it('returns unavailable when landing resolution has no owner context', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'no-owner-landing@example.com']);
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, $invitee->email);

    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    Model::clearBootedModels();

    expect(app(ResolveReferralInviteLandingAction::class)->handle((string) $created->token, $invitee)->outcome)
        ->toBe(ReferralInviteLandingOutcome::Unavailable);
});

it('returns unavailable when a global invite is not writable in tenant context', function (): void {
    config(['referrals.owner.include_global' => true]);

    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'global-landing@example.com']);
    $program = globalReferralProgram('global-landing-' . bin2hex(random_bytes(4)));
    $created = globalReferralInvite($program, $referrer, $invitee->email);

    expect(OwnerContext::withOwner($owner, fn () => app(ResolveReferralInviteLandingAction::class)->handle((string) $created->token, $invitee)->outcome))
        ->toBe(ReferralInviteLandingOutcome::Unavailable);
});

it('hides the invitee hash from serialized referral invites', function (): void {
    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner);
    $created = $this->newInvite($owner, $program, $referrer, 'hidden-hash@example.com');
    $invite = $created->invite->fresh();
    $hash = (string) $invite->getAttribute('invitee_hash');

    expect($hash)->not->toBe('')
        ->and(array_key_exists('invitee_hash', $invite->toArray()))->toBeFalse()
        ->and($invite->toJson())->not->toContain($hash);
});

it('expires due invites in chunked transactions with bounded queries', function (): void {
    $start = CarbonImmutable::parse('2026-06-01 12:00:00 UTC');
    CarbonImmutable::setTestNow($start);

    $owner = $this->newOwner();
    $referrer = User::factory()->create();
    $program = $this->newProgram($owner, ['invite_expiry_days' => 1]);
    $invites = collect(range(1, 5))->map(
        fn (int $index): ReferralInvite => $this->newInvite($owner, $program, $referrer, "batch-expire-{$index}@example.com")->invite,
    );

    CarbonImmutable::setTestNow($start->addDays(2));

    $connection = (new ReferralInvite)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $expired = app(ExpireReferralInvites::class)->handle(CarbonImmutable::now());
        $queryCount = count($connection->getQueryLog());
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect($expired)->toBe(5)
        ->and($invites->every(fn (ReferralInvite $invite): bool => $invite->fresh()->status === ReferralInviteStatus::Expired))->toBeTrue()
        ->and($queryCount)->toBeLessThanOrEqual(15);
});

it('serializes verified contact revocation and referral acceptance in both orders', function (): void {
    ExtractionRaceDatabase::run('referrals', function (ExtractionRaceDatabase $race): void {
        $owner = $this->newOwner();
        $referrer = User::factory()->create();
        $invitee = User::factory()->create(['email' => 'race-referral@example.test']);
        $program = $this->newProgram($owner);
        $created = $this->newInvite($owner, $program, $referrer, $invitee->email);
        $token = (string) $created->token;
        $target = fn (): User => User::query()->findOrFail($invitee->getKey());
        $accept = fn () => OwnerContext::withOwner($owner, fn () => app(ResolveReferralInviteLandingAction::class)->handle($token, $target()));
        $unverify = fn () => $target()->forceFill(['email_verified_at' => null])->save();

        $race->blocked($unverify, $accept);
        expect($race->onSecond($accept)->outcome)->toBe(ReferralInviteLandingOutcome::NoVerifiedContact);
        $target()->forceFill(['email_verified_at' => now()])->save();

        $race->blocked($accept, $unverify);
        $race->onSecond($unverify);

        expect($created->invite->fresh()->status)->toBe(ReferralInviteStatus::Accepted)
            ->and($race->onSecond($accept)->outcome)->toBe(ReferralInviteLandingOutcome::AlreadyClaimed);
    });
});
