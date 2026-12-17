<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\NotificationPayload;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedRedemption;
use AIArmada\AffiliateNetwork\Events\ApplicationApproved;
use AIArmada\AffiliateNetwork\Events\ApplicationSubmitted;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Events\OfferCreated;
use AIArmada\AffiliateNetwork\Events\OfferUpdated;
use AIArmada\AffiliateNetwork\Exceptions\CommercialEventConflict;
use AIArmada\AffiliateNetwork\Exceptions\ProgramPolicyAcceptanceRequired;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RevokeOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferCouponQuery;
use AIArmada\AffiliateNetwork\Features\Attribution\Queries\ResolveOfferLinkQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\CreateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\AcceptOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApplyToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ProposeOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordIntegrationSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RunSiteIntegrationHealth;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\IntegrationHealthQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliatePromotionCode;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class CapturingNotificationDispatcher implements NotificationDispatcher
{
    /** @var list<array{purpose: string, ownerType: ?string, ownerId: string|int|null, userId: ?string}> */
    public array $dispatched = [];

    public function dispatchToUser(
        string $userId,
        ?string $email,
        string $purpose,
        string $subjectType,
        string $subjectId,
        string $idempotencyKey,
        NotificationPayload $payload,
    ): void {
        $this->dispatched[] = ['purpose' => $purpose, 'ownerType' => null, 'ownerId' => null, 'userId' => $userId];
    }

    public function dispatchToOwner(
        ?string $ownerType,
        string | int | null $ownerId,
        string $purpose,
        string $subjectType,
        string $subjectId,
        string $idempotencyKey,
        NotificationPayload $payload,
    ): void {
        $this->dispatched[] = ['purpose' => $purpose, 'ownerType' => $ownerType, 'ownerId' => $ownerId, 'userId' => null];
    }
}

describe('cross-tenant application flow', function (): void {
    beforeEach(function (): void {
        config(['affiliate-network.owner.enabled' => true, 'affiliates.owner.enabled' => true]);
        $this->dispatcher = new CapturingNotificationDispatcher;
        app()->instance(NotificationDispatcher::class, $this->dispatcher);
    });

    test('applies to an offer owned by a different merchant and notifies that owner', function (): void {
        $merchant = User::factory()->create();

        $offer = OwnerContext::withOwner($merchant, function () use ($merchant): AffiliateOffer {
            $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => 'cross-owner-apply.example']);

            return AffiliateOffer::factory()->published()->forSite($site)->create([
                'requires_approval' => true,
                'visibility' => 'public',
            ]);
        });

        $creator = User::factory()->create();

        $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
            'code' => 'XTA' . uniqid(),
            'handle' => 'xta-' . uniqid(),
            'name' => 'Cross Tenant Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'contact_email' => $creator->email,
            'owner_type' => $creator->getMorphClass(),
            'owner_id' => (string) $creator->getKey(),
        ]));

        $application = OwnerContext::withOwner($creator, fn (): AffiliateOfferApplication => app(ApplyToOffer::class)
            ->execute((string) $offer->getKey(), (string) $affiliate->getKey()));

        expect($application->status)->toBe(ApplicationStatus::Pending)
            ->and($application->affiliate_id)->toBe((string) $affiliate->getKey());

        $affiliateId = (string) $affiliate->getKey();
        $offerId = (string) $offer->getKey();
        $enrollment = app(EnrollmentApi::class);

        expect(OwnerContext::withOwner($creator, fn (): array => $enrollment->creatorApplicationStatusMap($affiliateId, [$offerId])))
            ->toBe([$offerId => ApplicationStatus::Pending])
            ->and(OwnerContext::withOwner($creator, fn (): array => $enrollment->applicationStatusMap($affiliateId, [$offerId])))
            ->toBe([$offerId => null])
            ->and(OwnerContext::withOwner($merchant, fn (): array => $enrollment->applicationStatusMap($affiliateId, [$offerId])))
            ->toBe([$offerId => ApplicationStatus::Pending]);

        expect(fn () => OwnerContext::withOwner(User::factory()->create(), fn (): array => $enrollment->creatorApplicationStatusMap($affiliateId, [$offerId])))
            ->toThrow(AuthorizationException::class);

        $notification = collect($this->dispatcher->dispatched)
            ->firstWhere('purpose', 'affiliate-network.application_submitted');

        expect($notification)->not->toBeNull()
            ->and($notification['ownerType'])->toBe($merchant->getMorphClass())
            ->and((string) $notification['ownerId'])->toBe((string) $merchant->getKey());

        OwnerContext::withOwner($creator, function () use ($affiliate): void {
            expect(fn () => app(AffiliateRemoval::class)->delete((string) $affiliate->getKey()))
                ->toThrow(ValidationException::class);

            expect($affiliate->fresh())->not->toBeNull();
        });

        OwnerContext::withOwner($merchant, function () use ($application): void {
            expect($application->fresh())->not->toBeNull();
        });
    });

    test('emits pure DTO events carrying owner coordinates', function (): void {
        Event::fake([ApplicationSubmitted::class, ApplicationApproved::class, OfferCreated::class, OfferUpdated::class]);

        $merchant = User::factory()->create();

        OwnerContext::withOwner($merchant, function () use ($merchant): void {
            $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => 'dto-events.example']);

            app(CreateOffer::class)->execute($site->toRecord(), [
                'name' => 'DTO Offer',
                'requires_approval' => false,
            ]);
        });

        Event::assertDispatched(OfferCreated::class, function (OfferCreated $event) use ($merchant): bool {
            return $event->ownerType === $merchant->getMorphClass()
                && (string) $event->ownerId === (string) $merchant->getKey();
        });
    });

    test('the conversion recorded event is a pure DTO snapshot with counter revenue', function (): void {
        $snapshot = new NetworkLegSnapshot(
            id: 'leg-1',
            linkId: null,
            offerId: 'offer-1',
            siteId: null,
            affiliateId: 'aff-1',
            linkCode: null,
            revenueMinor: 10000,
            revenueCurrency: 'MYR',
            commissionMinor: 1000,
            commissionCurrency: 'MYR',
            feeMinor: 0,
            feeBp: 0,
            payoutMinor: 1000,
            tierRateBp: null,
            tierMinVolumeMinor: null,
            externalReference: 'ORDER-1',
            eventType: 'purchase',
            status: LegStatus::Posted,
            locksAt: null,
            lockedAt: null,
            fulfilledAt: null,
            statementId: null,
            couponCode: null,
            subId: null,
            subId2: null,
            subId3: null,
            payoutOperator: PayoutOperator::HostManual,
        );

        $event = new NetworkConversionRecorded($snapshot, 10000, 'MYR');

        expect($event->leg)->toBe($snapshot)
            ->and($event->counterRevenueMinor)->toBe(10000)
            ->and($event->currency)->toBe('MYR');
    });
});

test('managed promotion assets retain the issuing grant across merchant and creator scopes', function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliate-network.locking.default_days' => 0,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
        'affiliates.owner.auto_assign_on_create' => true,
    ]);

    $merchant = User::factory()->create();
    $creator = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'PROMO-' . uniqid(),
        'name' => 'Delegated promotion creator',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $creator->getMorphClass(),
        'owner_id' => (string) $creator->getKey(),
    ]));

    [$site, $program, $offer, $otherOffer] = OwnerContext::withOwner($merchant, function () use ($merchant): array {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => 'delegated-promotion.example']);
        $program = AffiliateProgram::create([
            'name' => 'Merchant promotion program',
            'status' => ProgramStatus::Active,
            'commission_type' => CommissionType::Percentage,
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'visibility' => 'public',
        ]);
        $attributes = ['managed_program_id' => $program->id, 'currency' => 'MYR', 'payout_operator' => PayoutOperator::AffiliateLedger];
        $offer = AffiliateOffer::factory()->published()->autoApprove()->forSite($site)->create($attributes);
        $otherOffer = AffiliateOffer::factory()->published()->autoApprove()->forSite($site)->create($attributes);

        return [$site, $program, $offer, $otherOffer];
    });

    $grants = app(ProgramParticipationAdministration::class);
    $scope = new ProgramParticipationScope($site->id, $offer->id, $offer->payout_operator->value);
    $otherScope = new ProgramParticipationScope($site->id, $otherOffer->id, $otherOffer->payout_operator->value);
    $issue = fn (ProgramParticipationScope $participation): string => OwnerContext::withOwner($merchant, fn (): string => $grants->issue($program->id, $affiliate->id, $participation));

    OwnerContext::withOwner($creator, function () use ($offer, $affiliate): void {
        expect(fn () => app(ApplyToOffer::class)->execute($offer->id, $affiliate->id))->toThrow(AuthorizationException::class);
    });

    $grant = $issue($scope);
    $otherGrant = $issue($otherScope);

    OwnerContext::withOwner($merchant, function () use ($offer, $affiliate): void {
        $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliate->id, ['network_fee_bp' => 2000], actorReference: 'merchant-actor');
        app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');
    });

    [$link, $coupon, $pass, $otherLink] = OwnerContext::withOwner($creator, function () use ($offer, $otherOffer, $affiliate, $grant, $otherGrant, $program): array {
        app(ApplyToOffer::class)->execute($offer->id, $affiliate->id);
        app(ApplyToOffer::class)->execute($otherOffer->id, $affiliate->id);
        $link = app(CreateOfferLink::class)->execute($offer->id, $affiliate->id);
        $coupon = app(AssignOfferCoupon::class)->execute($offer->id, $affiliate->id, 'DELEGATED10');
        $pass = app(AssignOfferCoupon::class)->issuePass($offer->id, $affiliate->id, CarbonImmutable::now()->addHour());
        $otherLink = app(CreateOfferLink::class)->execute($otherOffer->id, $affiliate->id);

        expect(AffiliateLink::query()->findOrFail($link->canonical_tracking_link_id)->participation_grant_id)->toBe($grant)
            ->and(AffiliateLink::query()->findOrFail($otherLink->canonical_tracking_link_id)->participation_grant_id)->toBe($otherGrant)
            ->and(AffiliatePromotionCode::query()->findOrFail($coupon->canonical_promotion_code_id)->participation_grant_id)->toBe($grant)
            ->and(AffiliatePromotionCode::query()->findOrFail($pass->canonical_promotion_code_id)->participation_grant_id)->toBe($grant)
            ->and(AffiliateProgram::query()->whereKey($program->id)->exists())->toBeFalse();

        return [$link, $coupon, $pass, $otherLink];
    });

    $links = app(ResolveOfferLinkQuery::class);
    $coupons = app(ResolveOfferCouponQuery::class);
    $slug = $link->link->slug;
    $otherSlug = $otherLink->link->slug;

    expect($links->bySlugUnscoped($slug, true)?->id)->toBe($link->id)
        ->and($coupons->forSite($site->id, $coupon->code)?->id)->toBe($coupon->id)
        ->and($coupons->forSite($site->id, $pass->code)?->id)->toBe($pass->id);

    $occurredAt = CarbonImmutable::now()->startOfSecond();
    $verifyEvent = static function (VerifiedManagedEvent $event): void {
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->once()->with($event->siteId, $event->externalReference, $event->eventType)->andReturn(new VerifiedMerchantEvent(
            $event->provider,
            $event->providerEventId,
            $event->siteId,
            $event->externalReference,
            $event->eventType,
            $event->revenueMinor,
            $event->currency,
            $event->occurredAt,
            $event->engineTouchAt,
            $event->networkClickId,
            $event->redemptionReference,
            $event->localOrderId,
        ));
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);
        app(ProgramAttributionAuthority::class)->verifyManagedEvent($event->siteId, $event->externalReference, $event->eventType, $event->revenueMinor, $event->currency, $event->occurredAt, $event->networkClickId, $event->redemptionReference);
    };
    $future = $occurredAt->addMinute();
    $futureRedemption = new VerifiedManagedRedemption('test-provider', 'delegated-future-redemption', 'delegated-future-evidence', $coupon->canonical_promotion_code_id, $site->id, $program->id, $affiliate->id, 'DELEGATED-FUTURE', 'purchase', 10000, 'MYR', $future, $future);
    $futureEvent = new VerifiedManagedEvent('test-source', 'delegated-future-event', $site->id, 'DELEGATED-FUTURE', 'purchase', 10000, 'MYR', $future, null, null, $futureRedemption->evidenceReference);

    $verifyEvent($futureEvent);

    expect(fn () => OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-FUTURE',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $future,
        redemption: $futureRedemption,
        sourceEvidence: $futureEvent,
    )))->toThrow(InvalidArgumentException::class);

    $supersededRedemption = new VerifiedManagedRedemption('test-provider', 'delegated-losing-redemption', 'delegated-losing-evidence', $pass->canonical_promotion_code_id, $site->id, $program->id, $affiliate->id, 'DELEGATED-ENGINE-WINS', 'purchase', 10000, 'MYR', $occurredAt, $occurredAt);
    $supersededEvent = new VerifiedManagedEvent('test-source', 'delegated-losing-event', $site->id, 'DELEGATED-ENGINE-WINS', 'purchase', 10000, 'MYR', $occurredAt, $occurredAt, null, $supersededRedemption->evidenceReference);
    $verifyEvent($supersededEvent);
    $superseded = OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-ENGINE-WINS',
        status: LegStatus::Superseded,
        couponCode: $pass->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $supersededRedemption,
        sourceEvidence: $supersededEvent,
    ));

    expect($superseded->participation_grant_id)->toBe($grant)
        ->and($superseded->participation_accepted_at)->toBeNull()
        ->and($superseded->payout_minor)->toBe(0);

    $redemption = new VerifiedManagedRedemption('test-provider', 'delegated-redemption-1', 'delegated-evidence-1', $coupon->canonical_promotion_code_id, $site->id, $program->id, $affiliate->id, 'DELEGATED-ORDER-1', 'purchase', 10000, 'MYR', $occurredAt, $occurredAt);
    $event = new VerifiedManagedEvent('test-source', 'delegated-event-1', $site->id, 'DELEGATED-ORDER-1', 'purchase', 10000, 'MYR', $occurredAt, null, null, $redemption->evidenceReference);
    expect(fn () => OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-ORDER-1',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $redemption,
        sourceEvidence: $event,
    )))->toThrow(CommercialEventConflict::class, 'Merchant source event has not been independently claimed with these exact terms.');

    $verifyEvent($event);
    $leg = OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-ORDER-1',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $redemption,
        sourceEvidence: $event,
    ));

    expect($leg->participation_grant_id)->toBe($grant)
        ->and($leg->participation_accepted_at)->not->toBeNull()
        ->and($leg->status)->toBe(LegStatus::Posted)
        ->and($leg->fee_bp)->toBe(2000)
        ->and($leg->fee_minor)->toBe(200)
        ->and($leg->payout_minor)->toBe(800);

    $policyVersionId = OwnerContext::withOwner($merchant, fn (): string => app(ProgramPolicyAdministration::class)->createDraft($program->id, [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]));
    OwnerContext::withOwner($merchant, fn () => app(ProgramPolicyAdministration::class)->activate($policyVersionId, $occurredAt->subDays(2)));

    $policyRedemption = new VerifiedManagedRedemption('test-provider', 'delegated-policy-redemption', 'delegated-policy-evidence', $coupon->canonical_promotion_code_id, $site->id, $program->id, $affiliate->id, 'DELEGATED-POLICY-1', 'purchase', 10000, 'MYR', $occurredAt, $occurredAt);
    $policyEvent = new VerifiedManagedEvent('test-source', 'delegated-policy-event', $site->id, 'DELEGATED-POLICY-1', 'purchase', 10000, 'MYR', $occurredAt, null, null, $policyRedemption->evidenceReference);
    $verifyEvent($policyEvent);

    $legCountBeforePolicy = NetworkConversionLeg::query()->withoutGlobalScopes()->count();
    $reservationCountBeforePolicy = MerchantFundingReservation::query()->withoutOwnerScope()->count();

    expect(fn () => OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-POLICY-1',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $policyRedemption,
        sourceEvidence: $policyEvent,
    )))->toThrow(ProgramPolicyAcceptanceRequired::class)
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->count())->toBe($legCountBeforePolicy)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->count())->toBe($reservationCountBeforePolicy);

    OwnerContext::withOwner($merchant, function () use ($affiliate, $program, $occurredAt): void {
        AffiliateProgramMembership::query()
            ->where('affiliate_id', $affiliate->id)
            ->where('program_id', $program->id)
            ->update(['approved_at' => $occurredAt->subHour()]);
    });

    CarbonImmutable::setTestNow($occurredAt->subMinute());

    try {
        OwnerContext::withOwner($merchant, fn () => app(ProgramPolicyAdministration::class)->accept($program->id, $policyVersionId, $affiliate->id, $affiliate->id, 'portal'));
    } finally {
        CarbonImmutable::setTestNow(null);
    }

    $verifyEvent($policyEvent);

    $policyLeg = OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-POLICY-1',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $policyRedemption,
        sourceEvidence: $policyEvent,
    ));

    expect($policyLeg->status)->toBe(LegStatus::Posted)
        ->and($policyLeg->payout_minor)->toBeGreaterThan(0);

    $verifyEvent($policyEvent);

    $policyReplay = OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-POLICY-1',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $policyRedemption,
        sourceEvidence: $policyEvent,
    ));

    expect($policyReplay->id)->toBe($policyLeg->id)
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->count())->toBe($legCountBeforePolicy + 1);

    $lateVersionId = OwnerContext::withOwner($merchant, fn (): string => app(ProgramPolicyAdministration::class)->createDraft($program->id, [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]));
    OwnerContext::withOwner($merchant, fn () => app(ProgramPolicyAdministration::class)->activate($lateVersionId, $occurredAt->subDay()));

    $lateRedemption = new VerifiedManagedRedemption('test-provider', 'delegated-late-redemption', 'delegated-late-evidence', $coupon->canonical_promotion_code_id, $site->id, $program->id, $affiliate->id, 'DELEGATED-POLICY-2', 'purchase', 10000, 'MYR', $occurredAt, $occurredAt);
    $lateEvent = new VerifiedManagedEvent('test-source', 'delegated-late-event', $site->id, 'DELEGATED-POLICY-2', 'purchase', 10000, 'MYR', $occurredAt, null, null, $lateRedemption->evidenceReference);
    $verifyEvent($lateEvent);

    expect(fn () => OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-POLICY-2',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $lateRedemption,
        sourceEvidence: $lateEvent,
    )))->toThrow(ProgramPolicyAcceptanceRequired::class);

    CarbonImmutable::setTestNow($occurredAt->addHour());

    try {
        OwnerContext::withOwner($merchant, fn () => app(ProgramPolicyAdministration::class)->accept($program->id, $lateVersionId, $affiliate->id, $affiliate->id, 'portal'));
    } finally {
        CarbonImmutable::setTestNow(null);
    }

    $verifyEvent($lateEvent);

    expect(fn () => OwnerContext::withOwner($creator, fn () => app(PostConversionLeg::class)->execute(
        $offer->id,
        $affiliate->id,
        10000,
        'MYR',
        'DELEGATED-POLICY-2',
        couponCode: $coupon->code,
        siteId: $site->id,
        occurredAt: $occurredAt,
        redemption: $lateRedemption,
        sourceEvidence: $lateEvent,
    )))->toThrow(ProgramPolicyAcceptanceRequired::class)
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->count())->toBe($legCountBeforePolicy + 1)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->count())->toBe($reservationCountBeforePolicy + 1);

    expect(fn () => app(MerchantLedger::class)->postExternalConversion(new ExternalConversion(
        source: 'marketplace',
        sourceScope: $site->id,
        sourceRef: 'forged',
        affiliateId: $affiliate->id,
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'DELEGATED-ORDER-1',
        commissionMinor: $leg->payout_minor + 1,
        occurredAt: $occurredAt,
        programId: $program->id,
        affiliatePromotionCodeId: $coupon->canonical_promotion_code_id,
        participationGrantId: $grant,
        acceptedLegId: $leg->id,
    )))->toThrow(InvalidArgumentException::class);

    expect(OwnerContext::withOwner($merchant, fn (): bool => $grants->revoke($grant)))->toBeTrue()
        ->and($links->bySlugUnscoped($slug, true))->toBeNull()
        ->and($coupons->forSite($site->id, $coupon->code))->toBeNull()
        ->and($coupons->forSite($site->id, $pass->code))->toBeNull()
        ->and($links->bySlugUnscoped($otherSlug, true)?->id)->toBe($otherLink->id);

    $fulfilled = app(FulfillConversionLeg::class)->execute($leg->id);
    expect($fulfilled->fulfilled_at)->not->toBeNull();

    OwnerContext::withOwner($creator, function () use ($leg, $grant): void {
        $conversion = AffiliateConversion::query()->where('accepted_external_leg_id', $leg->id)->sole();

        expect($conversion->participation_grant_id)->toBe($grant)
            ->and($conversion->commission_minor)->toBe($leg->payout_minor);
    });

    expect(app(FulfillConversionLeg::class)->execute($leg->id)->fulfilled_at)->not->toBeNull();

    $replacementGrant = $issue($scope);
    expect($replacementGrant)->not->toBe($grant)
        ->and($links->bySlugUnscoped($slug, true))->toBeNull()
        ->and($coupons->forSite($site->id, $coupon->code))->toBeNull();

    $replacement = OwnerContext::withOwner($creator, fn () => app(CreateOfferLink::class)->execute($offer->id, $affiliate->id));

    expect($links->bySlugUnscoped($replacement->link->slug, true)?->id)->toBe($replacement->id);

    OwnerContext::withOwner($merchant, fn () => app(RevokeOfferCoupon::class)->execute($coupon->id));
    OwnerContext::withOwner($creator, function () use ($coupon): void {
        expect(AffiliatePromotionCode::query()->findOrFail($coupon->canonical_promotion_code_id)->revoked_at)->not->toBeNull();
    });
});

test('merchant integration health respects owner access and historical cutoffs', function (): void {
    config(['affiliate-network.owner.enabled' => true]);
    $merchant = User::factory()->create();
    $other = User::factory()->create();
    $site = OwnerContext::withOwner($merchant, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($merchant)->create());
    $query = app(IntegrationHealthQuery::class);
    $health = app(RunSiteIntegrationHealth::class);

    OwnerContext::withOwner($merchant, function () use ($site, $query): void {
        $signal = app(RecordIntegrationSignal::class)->execute($site->id, 'request', 'failed', 'health-failure');
        $cutoff = $signal->occurred_at->subSecond();
        expect($query->forSite($site->id, $cutoff)['recent_failure_count'])->toBe(0)
            ->and($query->forSite($site->id, $cutoff)['last_activity_at'])->toBeNull()
            ->and($query->forSite($site->id)['recent_failure_count'])->toBe(1);
    });

    OwnerContext::withOwner($other, function () use ($site, $query, $health): void {
        expect(fn () => $query->forSite($site->id))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $health->execute($site->id))->toThrow(InvalidArgumentException::class);
    });

    expect(IntegrationHealthSignal::query()->withoutOwnerScope()->where('site_id', $site->id)->count())->toBe(1);
});
