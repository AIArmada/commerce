<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\OfferVisibility;
use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\OfferInvitationCreated;
use AIArmada\AffiliateNetwork\Exceptions\ApplicationAlreadySubmittedException;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RevokeOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferCouponQuery;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferLinkQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\AcceptOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\AcceptOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApplyToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApproveApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\InviteAffiliateToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ProposeOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RejectApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\TerminateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionCodeAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliatePromotionCode;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;

function marketplaceAffiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'MKT' . uniqid(),
        'handle' => 'market-' . uniqid(),
        'name' => 'Marketplace Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
}

function marketplaceOffer(array $attributes = []): AffiliateOffer
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'market-' . uniqid() . '.example']);

    return AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
        'requires_approval' => true,
        'visibility' => OfferVisibility::Public,
    ], $attributes));
}

describe('power feature: private offers and invitations', function (): void {
    test('a private offer rejects uninvited affiliates and accepts a token-gated invitation', function (): void {
        Event::fake([OfferInvitationCreated::class]);

        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private]);
        $affiliate = marketplaceAffiliate();

        expect(fn () => app(ApplyToOffer::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey()))
            ->toThrow(RuntimeException::class, 'invite-only');

        $invitation = app(InviteAffiliateToOffer::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), null, null, true);

        Event::assertDispatched(OfferInvitationCreated::class);

        $application = app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $affiliate->getKey());

        expect($application->status)->toBe(ApplicationStatus::Approved)
            ->and($invitation->fresh()->accepted_at)->not->toBeNull();
    });

    test('private offers cannot issue promotions before commercial invitation acceptance', function (bool $managed): void {
        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private, 'requires_approval' => false]);
        $affiliate = marketplaceAffiliate();

        if ($managed) {
            manageNetworkOffer($offer, $affiliate);
        }

        expect(fn () => app(CreateOfferLink::class)->execute($offer->id, $affiliate->id))
            ->toThrow(RuntimeException::class, 'not approved')
            ->and(fn () => app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'PRIVATE10'))
            ->toThrow(RuntimeException::class, 'not approved');

        $invitation = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliate->id, null, null, true);
        app(AcceptOfferInvitation::class)->execute($invitation->token, $affiliate->id);

        expect(app(CreateOfferLink::class)->execute($offer->id, $affiliate->id)->link_id)->not->toBeNull()
            ->and(app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'PRIVATE10')->is_active)->toBeTrue();
    })->with([false, true]);

    test('revoked commercial access disables existing promotions even for automatically approved offers', function (bool $managed): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();

        if ($managed) {
            manageNetworkOffer($offer, $affiliate);
        }

        $application = app(ApplyToOffer::class)->execute($offer->id, $affiliate->id);
        $link = app(CreateOfferLink::class)->execute($offer->id, $affiliate->id);
        $coupon = app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'REVOKE10');
        $slug = $link->trackedSlug() ?? throw new RuntimeException('Missing tracked link.');

        expect(app(ResolveOfferLinkQuery::class)->bySlug($slug)?->id)->toBe($link->id)
            ->and(app(ResolveOfferCouponQuery::class)->forSite($offer->site_id, $coupon->code)?->id)->toBe($coupon->id);

        app(RevokeApplication::class)->execute($application, 'commercial access withdrawn');

        expect(app(ResolveOfferLinkQuery::class)->bySlug($slug))->toBeNull()
            ->and(app(ResolveOfferCouponQuery::class)->forSite($offer->site_id, $coupon->code))->toBeNull()
            ->and(fn () => app(CreateOfferLink::class)->execute($offer->id, $affiliate->id))
            ->toThrow(RuntimeException::class, 'not approved')
            ->and(fn () => app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'REVOKE20'))
            ->toThrow(RuntimeException::class, 'not approved');
    })->with([false, true]);

    test('a targeted invitation cannot be applied or accepted by another affiliate for public or private offers', function (OfferVisibility $visibility): void {
        $offer = marketplaceOffer(['visibility' => $visibility]);
        $recipient = marketplaceAffiliate();
        $other = marketplaceAffiliate();
        $invitation = app(InviteAffiliateToOffer::class)->execute((string) $offer->getKey(), (string) $recipient->getKey());

        expect(fn () => app(ApplyToOffer::class)->execute((string) $offer->getKey(), (string) $other->getKey(), null, $invitation->token))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.')
            ->and(fn () => app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $other->getKey()))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.')
            ->and($invitation->fresh()->accepted_at)->toBeNull();

        $application = app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $recipient->getKey());

        expect($application->status)->toBe(ApplicationStatus::Approved);
    })->with([OfferVisibility::Public, OfferVisibility::Private]);

    test('token-only invitation grants access without a prefilled affiliate id', function (): void {
        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private]);
        $affiliate = marketplaceAffiliate();

        $invitation = app(InviteAffiliateToOffer::class)->execute((string) $offer->getKey(), null, null, null, false);
        $application = app(ApplyToOffer::class)->execute(
            (string) $offer->getKey(),
            (string) $affiliate->getKey(),
            null,
            $invitation->token,
        );

        expect($application->status)->toBe(ApplicationStatus::Pending)
            ->and($application->invitation_id)->toBe($invitation->getKey())
            ->and($invitation->fresh()->accepted_at)->not->toBeNull();

        $other = marketplaceAffiliate();
        expect(fn () => app(ApplyToOffer::class)->execute((string) $offer->getKey(), (string) $other->getKey(), null, $invitation->token))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.')
            ->and(fn () => app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $other->getKey()))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.');
    });

    test('invalid explicit invitation tokens never fall back to a public application', function (string $state): void {
        $offer = marketplaceOffer();
        $affiliate = marketplaceAffiliate();
        $offerId = (string) $offer->getKey();
        $affiliateId = (string) $affiliate->getKey();

        $invitation = $state === 'unknown' ? null : app(InviteAffiliateToOffer::class)->execute(
            $offerId,
            $affiliateId,
            expiresAt: $state === 'expired' ? CarbonImmutable::now()->subDay() : null,
        );

        if ($state === 'revoked' && $invitation !== null) {
            app(RevokeOfferInvitation::class)->execute($invitation);
        }

        $token = $invitation?->token ?? 'unknown-invitation-token';

        expect(fn () => app(ApplyToOffer::class)->execute($offerId, $affiliateId, null, $token))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.')
            ->and(fn () => app(AcceptOfferInvitation::class)->execute($token, $affiliateId))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.')
            ->and(AffiliateOfferApplication::query()->where('offer_id', $offerId)->exists())->toBeFalse();

        if ($invitation !== null) {
            expect($invitation->fresh()->accepted_at)->toBeNull();
        }

        $application = app(ApplyToOffer::class)->execute($offerId, $affiliateId);

        expect($application->status)->toBe(ApplicationStatus::Pending)
            ->and($application->invitation_id)->toBeNull();
    })->with(['expired', 'revoked', 'unknown']);

    test('failed enrollment rolls back consumption of an unrestricted invitation', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();
        $offerId = (string) $offer->getKey();
        $affiliateId = (string) $affiliate->getKey();
        $application = app(ApplyToOffer::class)->execute($offerId, $affiliateId);
        app(RevokeApplication::class)->execute($application, 'Revoked enrollment');

        $invitation = app(InviteAffiliateToOffer::class)->execute($offerId);

        expect(fn () => app(AcceptOfferInvitation::class)->execute($invitation->token, $affiliateId))
            ->toThrow(ApplicationAlreadySubmittedException::class)
            ->and($invitation->fresh()->accepted_at)->toBeNull()
            ->and($application->fresh()->status)->toBe(ApplicationStatus::Revoked);

        $other = marketplaceAffiliate();
        $accepted = app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $other->getKey());

        expect($accepted->invitation_id)->toBe($invitation->getKey())
            ->and($invitation->fresh()->accepted_at)->not->toBeNull();
    });

    test('an existing enrollment cannot consume another invitation', function (bool $requiresApproval): void {
        $offer = marketplaceOffer(['requires_approval' => $requiresApproval]);
        $affiliate = marketplaceAffiliate();
        $other = marketplaceAffiliate();
        $action = app(ApplyToOffer::class);
        $application = $action->execute($offer->id, $affiliate->id);
        $unrestricted = app(InviteAffiliateToOffer::class)->execute($offer->id);
        $targeted = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliate->id);

        expect(fn () => app(AcceptOfferInvitation::class)->execute($unrestricted->token, $affiliate->id))
            ->toThrow(ApplicationAlreadySubmittedException::class)
            ->and($unrestricted->fresh()->accepted_at)->toBeNull()
            ->and($action->execute($offer->id, $affiliate->id)->id)->toBe($application->id)
            ->and($targeted->fresh()->accepted_at)->toBeNull();

        $accepted = app(AcceptOfferInvitation::class)->execute($unrestricted->token, $other->id);

        expect($accepted->invitation_id)->toBe($unrestricted->id)
            ->and($unrestricted->fresh()->accepted_at)->not->toBeNull();
    })->with([true, false]);

    test('private enrollment replay without a new token preserves the accepted invitation', function (): void {
        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private]);
        $affiliate = marketplaceAffiliate();
        $invitation = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliate->id);
        $application = app(AcceptOfferInvitation::class)->execute($invitation->token, $affiliate->id);

        expect(app(ApplyToOffer::class)->execute($offer->id, $affiliate->id)->id)->toBe($application->id)
            ->and($application->fresh()->invitation_id)->toBe($invitation->id)
            ->and(fn () => app(AcceptOfferInvitation::class)->execute($invitation->token, $affiliate->id))
            ->toThrow(RuntimeException::class, 'Invitation is no longer valid.');
    });

    test('private reapplication consumes and binds only the new invitation after cooldown', function (): void {
        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private, 'requires_approval' => true]);
        $affiliate = marketplaceAffiliate();
        $first = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliate->id, autoApprove: false);
        $application = app(AcceptOfferInvitation::class)->execute($first->token, $affiliate->id);
        $application->update(['status' => ApplicationStatus::Rejected, 'rejected_at' => CarbonImmutable::now()->subDays(30)]);
        $second = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliate->id, autoApprove: false);

        $reapplied = app(AcceptOfferInvitation::class)->execute($second->token, $affiliate->id);

        expect($reapplied->id)->toBe($application->id)
            ->and($reapplied->status)->toBe(ApplicationStatus::Pending)
            ->and($reapplied->invitation_id)->toBe($second->id)
            ->and($reapplied->rejected_at)->toBeNull()
            ->and($second->fresh()->accepted_at)->not->toBeNull()
            ->and($first->fresh()->accepted_at)->not->toBeNull();
    });

    test('cancelled application review writes cannot report success', function (string $transition): void {
        $offer = marketplaceOffer(['requires_approval' => $transition !== 'revoke']);
        $affiliate = marketplaceAffiliate();
        $application = app(ApplyToOffer::class)->execute($offer->id, $affiliate->id);
        $originalStatus = $application->status;

        Event::fake([ApplicationApproved::class]);
        AffiliateOfferApplication::updating(fn (AffiliateOfferApplication $model): bool => $model->getKey() !== $application->getKey());

        $review = match ($transition) {
            'approve' => fn () => app(ApproveApplication::class)->execute($application),
            'reject' => fn () => app(RejectApplication::class)->execute($application, 'Rejected'),
            'revoke' => fn () => app(RevokeApplication::class)->execute($application, 'Revoked'),
        };

        expect($review)->toThrow(RuntimeException::class, 'was cancelled')
            ->and($application->fresh()->status)->toBe($originalStatus);
        Event::assertNotDispatched(ApplicationApproved::class);
    })->with(['approve', 'reject', 'revoke']);

    test('revoking an invitation invalidates it', function (): void {
        $offer = marketplaceOffer(['visibility' => OfferVisibility::Private]);
        $affiliate = marketplaceAffiliate();
        $invitation = app(InviteAffiliateToOffer::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());

        $revoked = app(RevokeOfferInvitation::class)->execute($invitation);

        expect($revoked->revoked_at)->not->toBeNull()
            ->and($revoked->isActive())->toBeFalse();

        expect(fn () => app(AcceptOfferInvitation::class)->execute($invitation->token, (string) $affiliate->getKey()))
            ->toThrow(RuntimeException::class);
    });
});

describe('power feature: custom deals override conversion rates', function (): void {
    test('a custom deal rate overrides the offer rate on conversion', function (): void {
        $offer = marketplaceOffer(['rate_base_bp' => 1000, 'requires_approval' => false]);
        $affiliate = marketplaceAffiliate();

        $agreement = app(ProposeOfferAgreement::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), [
            'rate_base_bp' => 3000,
        ], actorReference: 'merchant-actor');
        app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'DEAL-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'DEAL-1', 3000, 'MYR'),
        );

        expect($leg->commission_minor)->toBe(3000);
    });

    test('revoking a deal restores the offer rate', function (): void {
        $offer = marketplaceOffer(['rate_base_bp' => 1000, 'requires_approval' => false]);
        $affiliate = marketplaceAffiliate();

        $agreement = app(ProposeOfferAgreement::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), [
            'rate_base_bp' => 3000,
        ], actorReference: 'merchant-actor');
        app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');
        app(TerminateOfferAgreement::class)->execute((string) $agreement->getKey(), 'ended', 'merchant-actor');

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'DEAL-2',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'DEAL-2', 1000, 'MYR'),
        );

        expect(AffiliateOfferAgreement::query()->where('offer_id', $offer->getKey())->where('status', 'accepted')->exists())->toBeFalse()
            ->and($leg->commission_minor)->toBe(1000);
    });
});

describe('power feature: linkless promo-code attribution', function (): void {
    test('assigning and revoking a coupon toggles linkless attribution', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();

        $coupon = app(AssignOfferCoupon::class)->execute(
            (string) $offer->getKey(),
            (string) $affiliate->getKey(),
            'spring-save-10',
        );

        expect($coupon->code)->toBe('SPRING-SAVE-10')
            ->and($coupon->site_id)->toBe($offer->site_id);

        app(RevokeOfferCoupon::class)->execute((string) $coupon->getKey());

        expect($coupon->fresh()->is_active)->toBeFalse();
    });

    test('managed coupons delegate issuance and revocation to canonical Affiliates codes', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();
        manageNetworkOffer($offer, $affiliate);

        $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'managed-10');
        $code = AffiliatePromotionCode::query()->findOrFail($coupon->canonical_promotion_code_id);

        expect($code->affiliate_id)->toBe((string) $affiliate->getKey())
            ->and($code->program_id)->toBe($offer->managed_program_id)
            ->and($code->scope_reference)->toBe($offer->site_id)
            ->and($code->code)->toBe('MANAGED-10')
            ->and(app(ResolveOfferCouponQuery::class)->forSite($offer->site_id, 'managed-10')?->id)->toBe($coupon->id);

        app(PromotionCodeAdministration::class)->revoke($code->id, $code->affiliate_id, $code->program_id, $code->scope_reference);
        expect(app(ResolveOfferCouponQuery::class)->forSite($offer->site_id, 'managed-10'))->toBeNull()
            ->and($coupon->fresh()->is_active)->toBeTrue();

        app(RevokeOfferCoupon::class)->execute($coupon->id);
        expect($coupon->fresh()->is_active)->toBeFalse()
            ->and($code->fresh()->revoked_at)->not->toBeNull();
    });

    test('managed passes are opaque, scoped, expiring and revocable native promotion codes', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();
        manageNetworkOffer($offer, $affiliate);

        $expires = CarbonImmutable::now()->addHour()->startOfSecond();
        $pass = app(AssignOfferCoupon::class)->issuePass($offer->id, $affiliate->id, $expires);
        $code = AffiliatePromotionCode::query()->findOrFail($pass->canonical_promotion_code_id);
        $programId = (string) $offer->managed_program_id;
        $codes = app(PromotionCodeAdministration::class);

        expect($pass->code)->toMatch('/^[A-F0-9]{48}$/D')
            ->and($code->single_use)->toBeTrue()
            ->and($code->ends_at?->equalTo($expires))->toBeTrue()
            ->and($codes->resolvePass($programId, $offer->site_id, $pass->code, CarbonImmutable::now())?->id)->toBe($code->id)
            ->and($codes->resolvePass($programId, 'other-site', $pass->code, CarbonImmutable::now()))->toBeNull()
            ->and($codes->resolvePass($programId, $offer->site_id, $pass->code, $expires->addSecond()))->toBeNull();

        app(RevokeOfferCoupon::class)->execute($pass->id);

        expect($codes->resolvePass($programId, $offer->site_id, $pass->code, CarbonImmutable::now()))->toBeNull();
    });

    test('a coupon-only conversion records without a link', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();
        app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'PROMO1');

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'COUPON-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'COUPON-1', 1000, 'MYR'),
            couponCode: 'PROMO1',
        );

        expect($leg->link_id)->toBeNull()
            ->and($leg->coupon_code)->toBe('PROMO1')
            ->and($leg->status)->toBe(LegStatus::Posted)
            ->and(AffiliateOfferCoupon::query()->where('code', 'PROMO1')->exists())->toBeTrue();
    });

    test('coupon codes are unique per site', function (): void {
        $offer = marketplaceOffer(['requires_approval' => false]);
        $affiliate = marketplaceAffiliate();
        app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'DUP10');

        expect(fn () => app(AssignOfferCoupon::class)->execute(
            (string) $offer->getKey(),
            (string) marketplaceAffiliate()->getKey(),
            'DUP10',
        ))->toThrow(RuntimeException::class);
    });
});

test('a merchant can assign a coupon to an independently owned creator only for its own offer', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliates.owner.enabled' => true]);
    $merchant = User::factory()->create();
    $creator = User::factory()->create();
    $stranger = User::factory()->create();
    $offer = OwnerContext::withOwner($merchant, fn (): AffiliateOffer => marketplaceOffer(['requires_approval' => false]));
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => marketplaceAffiliate());

    expect(fn () => OwnerContext::withOwner($stranger, fn () => app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'DENIED')))
        ->toThrow(AuthorizationException::class);

    $coupon = OwnerContext::withOwner($merchant, fn (): AffiliateOfferCoupon => app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'AUTHORIZED'));

    expect($coupon->affiliate_id)->toBe($affiliate->id)
        ->and($coupon->offer_id)->toBe($offer->id)
        ->and(OwnerContext::withOwner($merchant, fn (): int => AffiliateOfferCoupon::query()->count()))->toBe(1)
        ->and(OwnerContext::withOwner($stranger, fn (): int => AffiliateOfferCoupon::query()->count()))->toBe(0);
});
