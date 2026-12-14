<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliateProfileRequired;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApplyToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApproveApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Queries\ApplicationStatusQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * @return array{AffiliateOffer, User}
 */
function networkJoinFixtures(string $domain): array
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => $domain]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'landing_url' => "https://{$domain}/landing",
        'visibility' => OfferVisibility::Public,
        'requires_approval' => true,
        'external_program_id' => (string) Str::uuid(),
        'metadata' => ['catalog_source' => 'local'],
    ]);

    return [$offer, User::factory()->create()];
}

describe('network identity join', function (): void {
    test('standalone network user without a merchant affiliate applies to a mirrored offer', function (): void {
        app()->instance(AffiliateIdentityResolver::class, new UserKeyIdentityDriver);
        [$offer, $user] = networkJoinFixtures('join-apply.example');

        $application = OwnerContext::withOwner($user, fn () => app(ApplyToOffer::class)
            ->execute($offer->id, (string) $user->getKey(), 'Let me promote.'));

        expect($application->status)->toBe(ApplicationStatus::Pending)
            ->and($application->affiliate_id)->toBe((string) $user->getKey())
            ->and(Affiliate::query()->exists())->toBeFalse()
            ->and(AffiliateProgramMembership::query()->exists())->toBeFalse();
    });

    test('approving the network application grants promotion rights', function (): void {
        [$offer] = networkJoinFixtures('join-approve.example');
        $userKey = (string) createTestAffiliate()->getKey();

        $application = app(ApplyToOffer::class)->execute($offer->id, $userKey);

        app(ApproveApplication::class)->execute($application);

        $query = app(ApplicationStatusQuery::class);

        expect($query->isApprovedForOffer($offer->id, $userKey))->toBeTrue()
            ->and($query->hasAppliedForOffer($offer->id, $userKey))->toBeTrue()
            ->and($query->applicationStatusForOffer($offer->id, $userKey))->toBe(ApplicationStatus::Approved);
    });

    test('unknown ids still cannot apply', function (): void {
        [$offer] = networkJoinFixtures('join-ghost.example');

        expect(fn () => app(ApplyToOffer::class)->execute($offer->id, (string) Str::uuid()))
            ->toThrow(AffiliateProfileRequired::class);
    });

    test('integrated identity rejects an unregistered host user', function (): void {
        [$offer, $user] = networkJoinFixtures('join-unregistered.example');

        expect(fn () => app(ApplyToOffer::class)->execute($offer->id, (string) $user->getKey()))
            ->toThrow(AffiliateProfileRequired::class);
    });

    test('ledger does not infer a payee from the network account email', function (): void {
        $user = User::factory()->create(['email' => 'linked-' . uniqid() . '@example.com']);
        $affiliate = createTestAffiliate();
        $affiliate->addContactMethod(new ContactMethodData(
            type: 'email',
            purpose: 'general',
            value: $user->email,
            isPrimary: true,
            isVerified: true,
            verifiedAt: CarbonImmutable::now(),
        ));

        $posted = app(NetworkLedger::class)->post(new NetworkConversionDraft(
            trackingRef: (string) Str::uuid(),
            offerId: (string) Str::uuid(),
            siteId: (string) Str::uuid(),
            affiliateId: (string) $user->getKey(),
            linkCode: 'JOIN1',
            revenueMinor: 89900,
            currency: 'MYR',
            externalReference: 'ORDER-JOIN-1',
            commissionMinor: 13485,
            occurredAt: CarbonImmutable::now(),
        ));

        expect($posted)->toBeNull()
            ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->getKey())->exists())->toBeFalse();
    });

    test('ledger posts nothing for users without a linked affiliate', function (): void {
        $user = User::factory()->create();

        $posted = app(NetworkLedger::class)->post(new NetworkConversionDraft(
            trackingRef: (string) Str::uuid(),
            offerId: (string) Str::uuid(),
            siteId: (string) Str::uuid(),
            affiliateId: (string) $user->getKey(),
            linkCode: 'JOIN2',
            revenueMinor: 89900,
            currency: 'MYR',
            externalReference: 'ORDER-JOIN-2',
            commissionMinor: 13485,
            occurredAt: CarbonImmutable::now(),
        ));

        expect($posted)->toBeNull()
            ->and(AffiliateConversion::query()->exists())->toBeFalse();
    });

    test('managed application enrolls in the canonical program without overriding its approval policy', function (): void {
        [$offer] = networkJoinFixtures('join-managed.example');
        $affiliate = createTestAffiliate();
        $program = AffiliateProgram::create([
            'name' => 'Managed enrollment',
            'status' => ProgramStatus::Active,
            'visibility' => ProgramVisibility::Public,
            'requires_approval' => true,
            'commission_type' => 'percentage',
            'default_commission_rate_basis_points' => 1000,
        ]);
        $offer->update(['managed_program_id' => $program->getKey(), 'requires_approval' => false]);

        $apply = app(ApplyToOffer::class);
        $application = $apply->execute($offer->id, (string) $affiliate->getKey());
        $membership = AffiliateProgramMembership::query()->sole();

        expect($application->status)->toBe(ApplicationStatus::Approved)
            ->and($membership->affiliate_id)->toBe($affiliate->getKey())
            ->and($membership->program_id)->toBe($program->getKey())
            ->and($membership->status)->toBe(MembershipStatus::Pending);

        $membership->update(['status' => MembershipStatus::Suspended]);
        expect($apply->execute($offer->id, (string) $affiliate->getKey())->getKey())->toBe($application->getKey())
            ->and(AffiliateProgramMembership::query()->count())->toBe(1)
            ->and($membership->fresh()->status)->toBe(MembershipStatus::Suspended);
    });

    test('existing merchant affiliates keep applying with their affiliate id', function (): void {
        [$offer] = networkJoinFixtures('join-affiliate.example');
        $affiliate = createTestAffiliate();

        $application = app(ApplyToOffer::class)->execute($offer->id, (string) $affiliate->getKey());

        expect($application->affiliate_id)->toBe((string) $affiliate->getKey());
    });
});
