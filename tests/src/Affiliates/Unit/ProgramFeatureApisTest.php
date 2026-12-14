<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Events\AffiliateProgramJoined;
use AIArmada\Affiliates\Events\AffiliateProgramLeft;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\MembershipRecord;
use AIArmada\Affiliates\Features\Programs\Api\MembershipReviewApi;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramTierManagement;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->affiliate = Affiliate::create([
        'code' => 'PROG-' . uniqid(),
        'name' => 'Program Test Affiliate',
        'contact_email' => 'prog@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $this->program = AffiliateProgram::create([
        'name' => 'Test Program',
        'slug' => 'test-program-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
    ]);
});

describe('Program feature APIs', function (): void {
    describe('getAvailablePrograms', function (): void {
        test('returns active public programs', function (): void {
            $result = app(MerchantCatalog::class)->availablePrograms();

            expect($result)->toBeArray();
            expect(array_column($result, 'program_id'))->toContain($this->program->id);
        });

        test('excludes inactive programs', function (): void {
            $inactiveProgram = AffiliateProgram::create([
                'name' => 'Inactive Program',
                'slug' => 'inactive-program-' . uniqid(),
                'status' => ProgramStatus::Draft,
                'visibility' => ProgramVisibility::Public,
            ]);

            $result = app(MerchantCatalog::class)->availablePrograms();

            expect(array_column($result, 'program_id'))->not->toContain($inactiveProgram->id);
        });

        test('excludes private programs', function (): void {
            $privateProgram = AffiliateProgram::create([
                'name' => 'Private Program',
                'slug' => 'private-program-' . uniqid(),
                'status' => ProgramStatus::Active,
                'visibility' => ProgramVisibility::Private,
            ]);

            $result = app(MerchantCatalog::class)->availablePrograms();

            expect(array_column($result, 'program_id'))->not->toContain($privateProgram->id);
        });
    });

    describe('joinProgram', function (): void {
        test('creates membership with approved status when no approval required', function (): void {
            $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            expect($membership)->toBeInstanceOf(MembershipRecord::class);
            expect($membership->status)->toBe(MembershipStatus::Approved->value);
            expect($membership->approvedAt)->not->toBeNull();
            expect($membership->appliedAt)->not->toBeNull();
        });

        test('creates membership with pending status when approval required', function (): void {
            $this->program->update(['requires_approval' => true]);

            $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            expect($membership->status)->toBe(MembershipStatus::Pending->value);
            expect($membership->approvedAt)->toBeNull();
        });

        test('retries return the original enrollment without dispatching another join event', function (): void {
            Event::fake([AffiliateProgramJoined::class]);

            $enrollment = app(ProgramEnrollment::class);
            $first = $enrollment->join($this->affiliate->id, $this->program->id);
            $second = $enrollment->join($this->affiliate->id, $this->program->id);

            expect($first->created)->toBeTrue()
                ->and($second->created)->toBeFalse()
                ->and($second->id)->toBe($first->id);

            Event::assertDispatchedTimes(AffiliateProgramJoined::class, 1);
        });

        test('rejects cross-tenant program joins when owner scoping is enabled', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);

            $ownerA = User::query()->create([
                'name' => 'Program Owner A',
                'email' => 'program-owner-a@example.com',
                'password' => 'secret',
            ]);

            $ownerB = User::query()->create([
                'name' => 'Program Owner B',
                'email' => 'program-owner-b@example.com',
                'password' => 'secret',
            ]);

            $affiliate = OwnerContext::withOwner($ownerA, fn (): Affiliate => Affiliate::create([
                'code' => 'JOIN-' . uniqid(),
                'name' => 'Scoped Affiliate',
                'contact_email' => 'join@example.com',
                'status' => Active::class,
                'commission_type' => CommissionType::Percentage,
                'commission_rate' => 1000,
                'currency' => 'USD',
            ]));

            $foreignProgram = OwnerContext::withOwner($ownerB, fn (): AffiliateProgram => AffiliateProgram::create([
                'name' => 'Foreign Program',
                'slug' => 'foreign-program-' . uniqid(),
                'status' => ProgramStatus::Active,
                'visibility' => ProgramVisibility::Public,
                'requires_approval' => false,
                'commission_type' => CommissionType::Percentage,
            ]));

            expect(fn () => OwnerContext::withOwner(
                $ownerA,
                fn (): MembershipRecord => app(ProgramEnrollment::class)->join($affiliate->id, $foreignProgram->id),
            ))->toThrow(AuthorizationException::class);
        });
    });

    describe('leaveProgram', function (): void {
        test('removes membership when exists', function (): void {
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
            app(ProgramEnrollment::class)->leave($this->affiliate->id, $this->program->id);

            expect(AffiliateProgramMembership::where([
                'affiliate_id' => $this->affiliate->id,
                'program_id' => $this->program->id,
            ])->exists())->toBeFalse();
        });

        test('does not throw if not a member', function (): void {
            app(ProgramEnrollment::class)->leave($this->affiliate->id, $this->program->id);

            expect((app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->active ?? false))->toBeFalse();
        });
    });

    describe('approveMembership', function (): void {
        test('approves pending membership', function (): void {
            $this->program->update(['requires_approval' => true]);

            $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
            expect($membership->status)->toBe(MembershipStatus::Pending->value);

            expect(app(MembershipReviewApi::class)->approve($membership->id, '11111111-1111-4111-8111-000000000008'))->toBeTrue();

            $membership = app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id);
            expect($membership->status)->toBe(MembershipStatus::Approved->value);
            expect($membership->approvedAt)->not->toBeNull();
        });
    });

    describe('upgradeTier', function (): void {
        test('throws exception if not a member', function (): void {
            $tier = AffiliateProgramTier::create([
                'program_id' => $this->program->id,
                'name' => 'Gold',
                'level' => 3,
                'commission_rate_basis_points' => 2000,
            ]);

            app(ProgramTierManagement::class)->upgrade($this->affiliate->id, $this->program->id, $tier->id);
        })->throws(RuntimeException::class, 'Affiliate is not a member of this program');

        test('upgrades affiliate to new tier', function (): void {
            $tier1 = AffiliateProgramTier::create([
                'program_id' => $this->program->id,
                'name' => 'Bronze',
                'level' => 1,
                'commission_rate_basis_points' => 1000,
            ]);

            $tier2 = AffiliateProgramTier::create([
                'program_id' => $this->program->id,
                'name' => 'Silver',
                'level' => 2,
                'commission_rate_basis_points' => 1500,
            ]);

            $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
            AffiliateProgramMembership::query()->findOrFail($membership->id)->update(['tier_id' => $tier1->id]);

            $result = app(ProgramTierManagement::class)->upgrade($this->affiliate->id, $this->program->id, $tier2->id);

            expect($result->tierId)->toBe($tier2->id);
        });

        test('rejects cross-tenant tier upgrades when owner scoping is enabled', function (): void {
            config()->set('affiliates.owner.enabled', true);
            config()->set('affiliates.owner.include_global', false);

            $ownerA = User::query()->create([
                'name' => 'Tier Owner A',
                'email' => 'tier-owner-a@example.com',
                'password' => 'secret',
            ]);

            $ownerB = User::query()->create([
                'name' => 'Tier Owner B',
                'email' => 'tier-owner-b@example.com',
                'password' => 'secret',
            ]);

            [$affiliate, $program] = OwnerContext::withOwner($ownerA, function (): array {
                $affiliate = Affiliate::create([
                    'code' => 'UPGRADE-' . uniqid(),
                    'name' => 'Scoped Tier Affiliate',
                    'contact_email' => 'upgrade@example.com',
                    'status' => Active::class,
                    'commission_type' => CommissionType::Percentage,
                    'commission_rate' => 1000,
                    'currency' => 'USD',
                ]);

                $program = AffiliateProgram::create([
                    'name' => 'Scoped Program',
                    'slug' => 'scoped-program-' . uniqid(),
                    'status' => ProgramStatus::Active,
                    'visibility' => ProgramVisibility::Public,
                    'requires_approval' => false,
                    'commission_type' => CommissionType::Percentage,
                ]);

                return [$affiliate, $program];
            });

            $foreignTier = OwnerContext::withOwner($ownerB, fn (): AffiliateProgramTier => AffiliateProgramTier::create([
                'program_id' => AffiliateProgram::create([
                    'name' => 'Foreign Tier Program',
                    'slug' => 'foreign-tier-program-' . uniqid(),
                    'status' => ProgramStatus::Active,
                    'visibility' => ProgramVisibility::Public,
                    'requires_approval' => false,
                    'commission_type' => CommissionType::Percentage,
                ])->getKey(),
                'name' => 'Foreign Tier',
                'level' => 2,
                'commission_rate_basis_points' => 1500,
            ]));

            OwnerContext::withOwner($ownerA, fn (): MembershipRecord => app(ProgramEnrollment::class)->join($affiliate->id, $program->id));

            expect(fn () => OwnerContext::withOwner(
                $ownerA,
                fn (): MembershipRecord => app(ProgramTierManagement::class)->upgrade($affiliate->id, $program->id, $foreignTier->id),
            ))->toThrow(RuntimeException::class, 'Selected tier does not belong to the specified program.');
        });
    });

    describe('isMember', function (): void {
        test('returns true when approved member', function (): void {
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            $result = (app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->active ?? false);

            expect($result)->toBeTrue();
        });

        test('returns false when not a member', function (): void {
            $result = (app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->active ?? false);

            expect($result)->toBeFalse();
        });

        test('returns false when pending member', function (): void {
            $this->program->update(['requires_approval' => true]);
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            $result = (app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->active ?? false);

            expect($result)->toBeFalse();
        });
    });

    describe('getMembership', function (): void {
        test('returns membership when exists', function (): void {
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            $result = app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id);

            expect($result)->toBeInstanceOf(MembershipRecord::class);
        });

        test('returns null when not a member', function (): void {
            $result = app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id);

            expect($result)->toBeNull();
        });

        test('returns the persisted tier identifier', function (): void {
            $tier = AffiliateProgramTier::create([
                'program_id' => $this->program->id,
                'name' => 'Bronze',
                'level' => 1,
                'commission_rate_basis_points' => 1000,
            ]);

            $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
            AffiliateProgramMembership::query()->findOrFail($membership->id)->update(['tier_id' => $tier->id]);

            $result = app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id);

            expect($result->tierId)->toBe($tier->id);
        });
    });

    describe('processTierUpgrades', function (): void {
        test('returns count of upgraded memberships', function (): void {
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            $result = app(ProgramTierManagement::class)->processUpgrades($this->program->id);

            expect($result)->toBeInt();
            expect($result)->toBeGreaterThanOrEqual(0);
        });

        test('only processes approved memberships', function (): void {
            $this->program->update(['requires_approval' => true]);
            app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);

            $result = app(ProgramTierManagement::class)->processUpgrades($this->program->id);

            expect($result)->toBe(0);
        });
    });

    describe('getAffiliatePrograms', function (): void {
        test('returns collection', function (): void {
            $result = app(ProgramMembershipReader::class)->programIds($this->affiliate->id);

            expect($result)->toBeArray();
        });
    });
});

test('membership review cannot overwrite a completed decision', function (): void {
    $this->program->update(['requires_approval' => true]);
    $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
    $review = app(MembershipReviewApi::class);

    expect($review->reject($membership->id))->toBeTrue()
        ->and($review->approve($membership->id, 'admin'))->toBeFalse()
        ->and(app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)->status)->toBe(MembershipStatus::Rejected->value);
});

test('automatic tier processing promotes to the highest eligible level without downgrading', function (): void {
    $bronze = AffiliateProgramTier::create([
        'program_id' => $this->program->id,
        'name' => 'Bronze',
        'level' => 1,
        'commission_rate_basis_points' => 1000,
        'min_conversions' => 0,
        'min_revenue' => 0,
    ]);
    $silver = AffiliateProgramTier::create([
        'program_id' => $this->program->id,
        'name' => 'Silver',
        'level' => 2,
        'commission_rate_basis_points' => 1500,
        'min_conversions' => 0,
        'min_revenue' => 0,
    ]);

    $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
    expect($membership->tierId)->toBe($bronze->id);
    $tiers = app(ProgramTierManagement::class);

    expect($tiers->processUpgrades($this->program->id))->toBe(1)
        ->and($tiers->processUpgrades($this->program->id))->toBe(0)
        ->and(app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)->tierId)->toBe($silver->id);
});

test('cross-owner participation requires an exact merchant grant and preserves both owner boundaries', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
    config()->set('affiliates.owner.auto_assign_on_create', true);

    $creator = User::factory()->create();
    $merchant = User::factory()->create();
    $foreign = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::create([
        'code' => 'GRANT-' . uniqid(),
        'name' => 'Granted Creator',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]));
    $program = OwnerContext::withOwner($merchant, fn (): AffiliateProgram => AffiliateProgram::create([
        'name' => 'Delegated Merchant Program',
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Private,
        'requires_approval' => true,
        'commission_type' => CommissionType::Percentage,
    ]));
    $scope = new ProgramParticipationScope('merchant-site', 'commercial-offer', 'affiliate-ledger');
    $grants = app(ProgramParticipationAdministration::class);
    $enrollment = app(ProgramEnrollment::class);
    $join = fn (ProgramParticipationScope $participation): MembershipRecord => OwnerContext::withOwner($creator, fn (): MembershipRecord => $enrollment->join($affiliate->id, $program->id, $participation));

    expect(fn () => $join($scope))->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($foreign, fn (): string => $grants->issue($program->id, $affiliate->id, $scope)))->toThrow(AuthorizationException::class);

    $grant = OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $scope));

    expect(OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $scope)))->toBe($grant)
        ->and(fn () => $join(new ProgramParticipationScope('foreign-site', 'commercial-offer', 'affiliate-ledger')))->toThrow(AuthorizationException::class)
        ->and(fn () => $join(new ProgramParticipationScope('merchant-site', 'foreign-offer', 'affiliate-ledger')))->toThrow(AuthorizationException::class)
        ->and(fn () => $join(new ProgramParticipationScope('merchant-site', 'commercial-offer', 'host-manual')))->toThrow(AuthorizationException::class);

    $membership = $join($scope);
    $otherScope = new ProgramParticipationScope('merchant-site', 'second-offer', 'affiliate-ledger');
    $otherGrant = OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $otherScope));

    expect($membership->isPending())->toBeTrue()
        ->and($join($scope)->id)->toBe($membership->id)
        ->and($join($otherScope)->id)->toBe($membership->id)
        ->and(OwnerContext::withOwner($creator, fn (): bool => AffiliateProgram::query()->whereKey($program->id)->exists()))->toBeFalse()
        ->and(fn () => OwnerContext::withOwner($creator, fn (): bool => AffiliateProgramMembership::query()->findOrFail($membership->id)->update(['status' => MembershipStatus::Approved])))->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($foreign, fn (): bool => $grants->review($grant, true)))->toThrow(ModelNotFoundException::class);

    expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->review($otherGrant, true)))->toBeTrue()
        ->and(OwnerContext::withOwner($merchant, fn (): bool => $grants->review($grant, false)))->toBeFalse()
        ->and($join($scope)->active)->toBeTrue()
        ->and(OwnerContext::withOwner($merchant, fn (): bool => $grants->revoke($grant)))->toBeTrue()
        ->and(OwnerContext::withOwner($merchant, fn (): bool => $grants->revoke($grant)))->toBeFalse()
        ->and(fn () => $join($scope))->toThrow(AuthorizationException::class)
        ->and($join($otherScope)->id)->toBe($membership->id)
        ->and($join($otherScope)->active)->toBeTrue()
        ->and(OwnerContext::withOwner($creator, fn (): bool => $enrollment->leave($affiliate->id, $program->id)))->toBeTrue();

    $replacement = $join($otherScope);
    expect($replacement->id)->not->toBe($membership->id)
        ->and($replacement->isPending())->toBeTrue()
        ->and(OwnerContext::withOwner($merchant, fn (): bool => $grants->revoke($otherGrant)))->toBeTrue()
        ->and(fn () => $join($otherScope))->toThrow(AuthorizationException::class);
});


test('cancelled program enrollment cannot report a membership', function (): void {
    Event::fake([AffiliateProgramJoined::class]);
    $affiliateId = $this->affiliate->id;
    AffiliateProgramMembership::creating(fn (AffiliateProgramMembership $membership): bool => $membership->affiliate_id !== $affiliateId);

    expect(fn () => app(ProgramEnrollment::class)->join($affiliateId, $this->program->id))->toThrow(RuntimeException::class, 'Program enrollment was cancelled.')
        ->and(app(ProgramMembershipReader::class)->find($affiliateId, $this->program->id))->toBeNull();
    Event::assertNotDispatched(AffiliateProgramJoined::class);
});

test('cancelled program relinquishment preserves membership', function (): void {
    $enrollment = app(ProgramEnrollment::class);
    $membership = $enrollment->join($this->affiliate->id, $this->program->id);
    Event::fake([AffiliateProgramLeft::class]);
    AffiliateProgramMembership::deleting(fn (AffiliateProgramMembership $model): bool => $model->id !== $membership->id);

    expect(fn () => $enrollment->leave($this->affiliate->id, $this->program->id))->toThrow(RuntimeException::class, 'Program relinquishment was cancelled.')
        ->and(app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->id)->toBe($membership->id);
    Event::assertNotDispatched(AffiliateProgramLeft::class);
});


test('cancelled native membership review preserves the pending decision', function (bool $approve): void {
    $this->program->update(['requires_approval' => true]);
    $membership = app(ProgramEnrollment::class)->join($this->affiliate->id, $this->program->id);
    Event::fake([AffiliateProgramJoined::class]);
    AffiliateProgramMembership::updating(fn (AffiliateProgramMembership $model): bool => $model->id !== $membership->id);
    $review = app(MembershipReviewApi::class);

    expect(fn () => $approve ? $review->approve($membership->id) : $review->reject($membership->id))->toThrow(RuntimeException::class, 'was cancelled')
        ->and(app(ProgramMembershipReader::class)->find($this->affiliate->id, $this->program->id)?->status)->toBe(MembershipStatus::Pending->value);
    Event::assertNotDispatched(AffiliateProgramJoined::class);
})->with([true, false]);
