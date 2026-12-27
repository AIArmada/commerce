<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementResponsibility;
use AIArmada\AffiliateNetwork\Drivers\DenyCommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\AcceptOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\InviteAffiliateToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ProposeOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RejectOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RenewOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\TerminateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function agreementOffer(array $attributes = []): AffiliateOffer
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'agreement-' . uniqid() . '.example']);

    return AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'landing_url' => 'https://agreement.example/offer',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
        'payout_operator' => PayoutOperator::HostManual,
    ], $attributes));
}

it('serializes concurrent proposals as immutable incrementing versions', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $first = DB::connection();
    $original = DB::getDefaultConnection();
    $configuration = $first->getConfig();
    unset($configuration['name']);
    config()->set('database.connections.agreement_round_competing', $configuration);
    $second = DB::connection('agreement_round_competing');
    $second->statement("SET lock_timeout = '500ms'");

    try {
        $first->beginTransaction();
        $versionOne = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1200], actorReference: 'merchant-actor');

        DB::setDefaultConnection('agreement_round_competing');
        expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1300], actorReference: 'merchant-actor'))
            ->toThrow(QueryException::class, '55P03')
            ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(0);

        $first->commit();

        $versionTwo = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1300], actorReference: 'merchant-actor');

        expect($versionOne->version)->toBe(1)
            ->and($versionTwo->version)->toBe(2)
            ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(2)
            ->and($versionTwo->status)->toBe(AgreementStatus::Proposed)
            ->and($versionOne->fresh()->rate_base_bp)->toBe(1200);
    } finally {
        while ($first->transactionLevel() > 0) {
            $first->rollBack();
        }

        DB::setDefaultConnection($original);
        DB::purge('agreement_round_competing');
    }
});

it('accepts new versions without rewriting prior accepted terms and snapshots terms onto obligations', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) createTestAffiliate()->getKey();
    $v1 = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 1000,
        'network_fee_bp' => 1000,
        'payment_terms_days' => 14,
        'settlement_responsibility' => 'merchant',
    ], actorReference: 'merchant-actor');
    $acceptedV1 = app(AcceptOfferAgreement::class)->execute((string) $v1->getKey(), 'creator-actor');
    $v2 = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 2500,
        'network_fee_bp' => 2000,
        'payment_terms_days' => 30,
        'settlement_responsibility' => 'network',
    ], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $v2->getKey(), 'creator-actor');

    expect($acceptedV1->fresh()->status)->toBe(AgreementStatus::Superseded)
        ->and($acceptedV1->fresh()->rate_base_bp)->toBe(1000)
        ->and($acceptedV1->fresh()->network_fee_bp)->toBe(1000)
        ->and($acceptedV1->fresh()->accepted_at)->not->toBeNull();

    expect(fn () => $acceptedV1->fresh()->update(['rate_base_bp' => 9999]))->toThrow(LogicException::class);

    $terms = app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId);
    expect($terms?->version)->toBe(2)
        ->and($terms?->rateBaseBp)->toBe(2500)
        ->and($terms?->settlementResponsibility)->toBe(SettlementResponsibility::Network)
        ->and($terms?->paymentTermsDays)->toBe(30);

    $leg = app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: $affiliateId,
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'AGREE-1',
        externalCommission: externalNetworkCommission($offer->id, 'AGREE-1', 2500, 'MYR'),
    );

    expect($leg->agreement_id)->toBe((string) $v2->getKey())
        ->and($leg->agreement_version)->toBe(2)
        ->and($leg->fee_bp)->toBe(2000)
        ->and($leg->fee_minor)->toBe(500)
        ->and($leg->settlement_responsibility)->toBe('network')
        ->and($leg->payment_terms_days)->toBe(30)
        ->and($leg->metadata['commercial_agreement']['version'])->toBe(2);

    app(TerminateOfferAgreement::class)->execute((string) $v2->getKey(), 'replaced', 'merchant-actor');
    expect($leg->fresh()->agreement_version)->toBe(2)
        ->and($leg->fresh()->fee_minor)->toBe(500)
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDay()))->toBeNull();
});

it('retains historical accepted terms for occurrence times and supports renewal and rejection', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $start = CarbonImmutable::now()->subDays(10)->startOfSecond();
    $v1 = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 900, 'starts_at' => $start], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $v1->getKey(), 'creator-actor');
    app(TerminateOfferAgreement::class)->execute((string) $v1->getKey(), 'ended', 'merchant-actor');
    $v2 = app(RenewOfferAgreement::class)->execute((string) $v1->getKey(), ['rate_base_bp' => 1800, 'starts_at' => CarbonImmutable::now()->addDay()], 'merchant-actor');
    $rejected = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 500], actorReference: 'merchant-actor');

    expect($v2->version)->toBe(2)
        ->and($v2->renewed_from_id)->toBe((string) $v1->getKey())
        ->and($v2->status)->toBe(AgreementStatus::Proposed);

    app(RejectOfferAgreement::class)->execute((string) $rejected->getKey(), 'merchant-actor');
    expect($rejected->fresh()->status)->toBe(AgreementStatus::Rejected)
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, $start->addDay()))->toBeNull()
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now())?->version)->toBeNull();

    app(AcceptOfferAgreement::class)->execute((string) $v2->getKey(), 'creator-actor');
    expect(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDays(2))?->version)->toBe(2);
});

it('keeps managed program commission terms under Affiliates authority while versioning fee and settlement terms', function (): void {
    $programId = (string) Str::uuid();
    $offer = agreementOffer(['managed_program_id' => $programId, 'payout_operator' => PayoutOperator::AffiliateLedger]);
    $affiliateId = (string) Str::uuid();

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 2000], actorReference: 'merchant-actor'))
        ->toThrow(ValidationException::class);

    $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'network_fee_bp' => 1500,
        'settlement_operator' => PayoutOperator::AffiliateLedger->value,
        'settlement_responsibility' => 'network',
        'payment_terms_days' => 7,
    ], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');

    expect($agreement->rate_base_bp)->toBeNull()
        ->and($agreement->network_fee_bp)->toBe(1500)
        ->and($agreement->settlement_operator)->toBe(PayoutOperator::AffiliateLedger)
        ->and($agreement->settlement_responsibility)->toBe(SettlementResponsibility::Network);
});

it('requires owner access for proposals and preserves expired and future effective windows', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    [$offer] = OwnerContext::withOwner($owner, fn (): array => [agreementOffer()]);
    $affiliateId = (string) Str::uuid();

    expect(fn () => OwnerContext::withOwner($other, fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100], actorReference: 'merchant-actor')))
        ->toThrow(ModelNotFoundException::class);

    $future = OwnerContext::withOwner($owner, fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 1400,
        'starts_at' => CarbonImmutable::now()->addDays(2),
        'ends_at' => CarbonImmutable::now()->addDays(5),
    ], actorReference: 'merchant-actor'));
    OwnerContext::withOwner($owner, fn () => app(AcceptOfferAgreement::class)->execute((string) $future->getKey(), 'creator-actor'));

    expect(OwnerContext::withOwner($owner, fn () => app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now())))->toBeNull()
        ->and(OwnerContext::withOwner($owner, fn () => app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDays(3))?->version))->toBe(1)
        ->and(OwnerContext::withOwner($owner, fn () => app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDays(6))))->toBeNull();
});

it('rejects unauthorized and self-acceptance actors', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100], actorReference: 'intruder'))
        ->toThrow(AuthorizationException::class);

    $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100], actorReference: 'merchant-actor');

    expect(fn () => app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'intruder'))
        ->toThrow(AuthorizationException::class);

    app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');
    expect($agreement->fresh()->accepted_by)->toBe('creator-actor')
        ->and(fn () => app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects expired proposals and keeps prior accepted terms until a future version starts', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $expired = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 100,
        'starts_at' => CarbonImmutable::now()->subDays(3),
        'ends_at' => CarbonImmutable::now()->subDay(),
    ], actorReference: 'merchant-actor');

    expect(fn () => app(AcceptOfferAgreement::class)->execute((string) $expired->getKey(), 'creator-actor'))->toThrow(InvalidArgumentException::class);

    $v1 = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $v1->getKey(), 'creator-actor');
    $v2 = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 2000,
        'starts_at' => CarbonImmutable::now()->addDays(2),
    ], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $v2->getKey(), 'creator-actor');

    expect($v1->fresh()->status)->toBe(AgreementStatus::Accepted)
        ->and($v1->fresh()->superseded_by_id)->toBe((string) $v2->getKey())
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addHour())?->agreementId)->toBe((string) $v1->getKey())
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDays(3))?->agreementId)->toBe((string) $v2->getKey());

    $retro = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 500,
        'starts_at' => CarbonImmutable::now()->subDays(5),
    ], actorReference: 'merchant-actor');
    expect(fn () => app(AcceptOfferAgreement::class)->execute((string) $retro->getKey(), 'creator-actor'))->toThrow(InvalidArgumentException::class)
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->subDays(4)))->toBeNull()
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addHour())?->agreementId)->toBe((string) $v1->getKey())
        ->and(app(EnrollmentApi::class)->activeAgreementFor($offer->id, $affiliateId, CarbonImmutable::now()->addDays(3))?->agreementId)->toBe((string) $v2->getKey());
});

it('never resurrects superseded terms in gaps between accepted commercial agreements', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $now = CarbonImmutable::now()->startOfSecond();
    $propose = app(ProposeOfferAgreement::class);
    $accept = app(AcceptOfferAgreement::class);
    $first = $propose->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
    $accept->execute($first->id, 'creator-actor');
    $second = $propose->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 2000, 'starts_at' => $now->addDays(2), 'ends_at' => $now->addDays(4),
    ], actorReference: 'merchant-actor');
    $accept->execute($second->id, 'creator-actor');
    $third = $propose->execute($offer->id, $affiliateId, [
        'rate_base_bp' => 3000, 'starts_at' => $now->addDays(6),
    ], actorReference: 'merchant-actor');
    $accept->execute($third->id, 'creator-actor');

    $enrollment = app(EnrollmentApi::class);
    expect($enrollment->activeAgreementFor($offer->id, $affiliateId, $now->addDay())?->agreementId)->toBe($first->id)
        ->and($enrollment->activeAgreementFor($offer->id, $affiliateId, $now->addDays(3))?->agreementId)->toBe($second->id)
        ->and($enrollment->activeAgreementFor($offer->id, $affiliateId, $now->addDays(5)))->toBeNull()
        ->and($enrollment->activeAgreementFor($offer->id, $affiliateId, $now->addDays(7))?->agreementId)->toBe($third->id);
});

it('renews managed agreements without copying canonical program pricing', function (): void {
    $offer = agreementOffer(['managed_program_id' => (string) Str::uuid(), 'payout_operator' => PayoutOperator::AffiliateLedger]);
    $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, (string) Str::uuid(), [
        'network_fee_bp' => 1500,
        'settlement_operator' => PayoutOperator::AffiliateLedger->value,
    ], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute($agreement->id, 'creator-actor');

    $renewed = app(RenewOfferAgreement::class)->execute($agreement->id, [], 'merchant-actor');

    expect($renewed->renewed_from_id)->toBe($agreement->id)
        ->and($renewed->currency)->toBe($offer->currency)
        ->and($renewed->network_fee_bp)->toBe(1500)
        ->and($renewed->rate_base_bp)->toBeNull()
        ->and(fn () => app(RenewOfferAgreement::class)->execute($agreement->id, ['currency' => 'USD'], 'merchant-actor'))->toThrow(ValidationException::class);
});

it('distinguishes same-instant termination from cancellation of a future agreement', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $at = CarbonImmutable::now()->startOfSecond();
    $propose = app(ProposeOfferAgreement::class);
    $accept = app(AcceptOfferAgreement::class);
    $terminate = app(TerminateOfferAgreement::class);
    $enrollment = app(EnrollmentApi::class);
    CarbonImmutable::setTestNow($at);

    try {
        $first = $propose->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
        $accept->execute($first->id, 'creator-actor');
        $future = $propose->execute($offer->id, $affiliateId, ['rate_base_bp' => 2000, 'starts_at' => $at->addDays(2)], actorReference: 'merchant-actor');
        $accept->execute($future->id, 'creator-actor');
        $terminate->execute($future->id, 'cancelled', 'merchant-actor');

        expect($enrollment->activeAgreementFor($offer->id, $affiliateId, $at->addDays(3))?->agreementId)->toBe($first->id);

        $replacement = $propose->execute($offer->id, $affiliateId, ['rate_base_bp' => 3000], actorReference: 'merchant-actor');
        $accept->execute($replacement->id, 'creator-actor');
        $terminate->execute($replacement->id, 'ended', 'merchant-actor');

        expect($replacement->fresh()->wasCancelledBeforeStart())->toBeFalse()
            ->and($future->fresh()->wasCancelledBeforeStart())->toBeTrue()
            ->and($enrollment->activeAgreementFor($offer->id, $affiliateId, $at->addDay()))->toBeNull()
            ->and(fn () => $terminate->execute($first->id, 'superseded', 'merchant-actor'))->toThrow(InvalidArgumentException::class);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('protects accepted agreement history from enrollment deletion and rejects unrelated renewal references', function (): void {
    $offer = agreementOffer();
    $otherOffer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $propose = app(ProposeOfferAgreement::class);
    $proposed = $propose->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');

    expect(fn () => $propose->execute($offer->id, $affiliateId, [], $proposed->id, 'merchant-actor'))->toThrow(ValidationException::class);

    expect(fn () => app(RenewOfferAgreement::class)->execute((string) $proposed->getKey(), [], 'merchant-actor'))->toThrow(ValidationException::class);

    app(AcceptOfferAgreement::class)->execute($proposed->id, 'creator-actor');

    expect(fn () => $propose->execute($otherOffer->id, $affiliateId, [], $proposed->id, 'merchant-actor'))->toThrow(ValidationException::class)
        ->and(fn () => $propose->execute($offer->id, (string) Str::uuid(), [], $proposed->id, 'merchant-actor'))->toThrow(ValidationException::class)
        ->and(fn () => $propose->execute($offer->id, $affiliateId, [], 'invalid', 'merchant-actor'))->toThrow(ValidationException::class)
        ->and(fn () => app(EnrollmentApi::class)->deleteForOffer($offer->id))->toThrow(LogicException::class);

    expect($proposed->fresh()->status)->toBe(AgreementStatus::Accepted)
        ->and($proposed->fresh()->accepted_at)->not->toBeNull();
});

it('rechecks proposal authority inside the locked transaction', function (): void {
    $offer = agreementOffer();
    $authorizer = new class implements CommercialAgreementAuthorizer
    {
        public int $proposeCalls = 0;

        public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void
        {
            if (++$this->proposeCalls > 1) {
                throw new AuthorizationException('Proposal authority was revoked.');
            }
        }

        public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void {}

        public function assertCanManage(string $agreementId, ?string $actorReference): void {}
    };
    app()->instance(CommercialAgreementAuthorizer::class, $authorizer);

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, (string) Str::uuid(), ['rate_base_bp' => 100], actorReference: 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($authorizer->proposeCalls)->toBe(2)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(0);
});

it('rechecks management authority inside the locked transaction for rejection, termination and renewal', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $proposed = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
    $accepted = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1100], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $accepted->getKey(), 'creator-actor');

    $authorizer = new class implements CommercialAgreementAuthorizer
    {
        public int $lockedManageCalls = 0;

        public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void {}

        public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void {}

        public function assertCanManage(string $agreementId, ?string $actorReference): void
        {
            if (DB::transactionLevel() > 0) {
                $this->lockedManageCalls++;

                throw new AuthorizationException('Management authority was revoked.');
            }
        }
    };
    app()->instance(CommercialAgreementAuthorizer::class, $authorizer);

    expect(fn () => app(RejectOfferAgreement::class)->execute((string) $proposed->getKey(), 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($proposed->fresh()->status)->toBe(AgreementStatus::Proposed)
        ->and($authorizer->lockedManageCalls)->toBe(1);

    expect(fn () => app(TerminateOfferAgreement::class)->execute((string) $accepted->getKey(), 'ended', 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($accepted->fresh()->status)->toBe(AgreementStatus::Accepted)
        ->and($authorizer->lockedManageCalls)->toBe(2);

    expect(fn () => app(RenewOfferAgreement::class)->execute((string) $accepted->getKey(), [], 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($authorizer->lockedManageCalls)->toBe(3)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(2);
});

it('fails closed with the shipped deny authorizer and without any authorizer', function (): void {
    $offer = agreementOffer();
    app()->instance(CommercialAgreementAuthorizer::class, new DenyCommercialAgreementAuthorizer);

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, (string) Str::uuid(), ['rate_base_bp' => 100], actorReference: 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => (new ProposeOfferAgreement(null))->execute($offer->id, (string) Str::uuid(), ['rate_base_bp' => 100], actorReference: 'merchant-actor'))
        ->toThrow(ValidationException::class)
        ->and(fn () => (new RejectOfferAgreement(null))->execute((string) Str::uuid(), 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(0);
});

it('requires both proposal and source management authority for renewals via every entry point', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $authorizer = new class implements CommercialAgreementAuthorizer
    {
        public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void
        {
            if (! in_array($actorReference, ['proposal-only-actor', 'merchant-actor'], true)) {
                throw new AuthorizationException('Unauthorized agreement proposer.');
            }
        }

        public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void
        {
            if ($actorReference !== 'creator-actor') {
                throw new AuthorizationException('Unauthorized agreement acceptor.');
            }
        }

        public function assertCanManage(string $agreementId, ?string $actorReference): void
        {
            if (! in_array($actorReference, ['manage-only-actor', 'merchant-actor'], true)) {
                throw new AuthorizationException('Unauthorized agreement manager.');
            }
        }
    };
    app()->instance(CommercialAgreementAuthorizer::class, $authorizer);

    $source = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $source->getKey(), 'creator-actor');

    expect(fn () => app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'proposal-only-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1500], (string) $source->getKey(), 'proposal-only-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'manage-only-actor'))
        ->toThrow(AuthorizationException::class)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(1);

    $fresh = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1200], actorReference: 'proposal-only-actor');

    expect($fresh->renewed_from_id)->toBeNull()
        ->and($fresh->status)->toBe(AgreementStatus::Proposed);

    $renewed = app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'merchant-actor');

    expect($renewed->renewed_from_id)->toBe((string) $source->getKey())
        ->and($renewed->status)->toBe(AgreementStatus::Proposed);

    $directRenewal = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1600], (string) $source->getKey(), 'merchant-actor');

    expect($directRenewal->renewed_from_id)->toBe((string) $source->getKey())
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(4);
});

it('denies renewals when management authority is revoked inside the transaction', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $source = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor');
    app(AcceptOfferAgreement::class)->execute((string) $source->getKey(), 'creator-actor');

    $authorizer = new class implements CommercialAgreementAuthorizer
    {
        public int $lockedManageCalls = 0;

        public function assertCanPropose(string $offerId, string $affiliateId, ?string $actorReference): void {}

        public function assertCanAccept(string $agreementId, ?string $proposedBy, ?string $actorReference): void {}

        public function assertCanManage(string $agreementId, ?string $actorReference): void
        {
            if (DB::transactionLevel() > 0) {
                $this->lockedManageCalls++;

                throw new AuthorizationException('Management authority was revoked.');
            }
        }
    };
    app()->instance(CommercialAgreementAuthorizer::class, $authorizer);

    expect(fn () => app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($authorizer->lockedManageCalls)->toBe(1);

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1500], (string) $source->getKey(), 'merchant-actor'))
        ->toThrow(AuthorizationException::class)
        ->and($authorizer->lockedManageCalls)->toBe(2)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(1);
});

it('rejects cross-owner renewals through renewal and direct proposal entries', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    [$offer] = OwnerContext::withOwner($owner, fn (): array => [agreementOffer()]);
    $affiliateId = (string) Str::uuid();
    $source = OwnerContext::withOwner($owner, fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1000], actorReference: 'merchant-actor'));
    OwnerContext::withOwner($owner, fn () => app(AcceptOfferAgreement::class)->execute((string) $source->getKey(), 'creator-actor'));

    expect(fn () => OwnerContext::withOwner($other, fn () => app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'merchant-actor')))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => OwnerContext::withOwner($other, fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 1500], (string) $source->getKey(), 'merchant-actor')))
        ->toThrow(ModelNotFoundException::class)
        ->and(AffiliateOfferAgreement::query()->withoutOwnerScope()->where('offer_id', $offer->id)->count())->toBe(1);

    $renewed = OwnerContext::withOwner($owner, fn () => app(RenewOfferAgreement::class)->execute((string) $source->getKey(), [], 'merchant-actor'));

    expect($renewed->renewed_from_id)->toBe((string) $source->getKey())
        ->and($renewed->status)->toBe(AgreementStatus::Proposed);
});

it('bounds actor references to varchar(255) across agreement and invitation actions', function (): void {
    $offer = agreementOffer();
    $affiliateId = (string) Str::uuid();
    $max = 'admin:' . str_repeat('a', 249);
    $tooLong = 'admin:' . str_repeat('a', 250);

    expect(fn () => app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100], actorReference: $tooLong))
        ->toThrow(ValidationException::class);

    $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100], actorReference: $max);

    expect($agreement->proposed_by)->toBe($max)
        ->and(fn () => app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), $tooLong))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(RejectOfferAgreement::class)->execute((string) $agreement->getKey(), $tooLong))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(TerminateOfferAgreement::class)->execute((string) $agreement->getKey(), 'ended', $tooLong))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliateId, $tooLong))
        ->toThrow(ValidationException::class);

    $invitation = app(InviteAffiliateToOffer::class)->execute($offer->id, $affiliateId, $max);

    expect($invitation->invited_by)->toBe($max);

    app(AcceptOfferAgreement::class)->execute((string) $agreement->getKey(), 'creator-actor');

    expect(fn () => app(TerminateOfferAgreement::class)->execute((string) $agreement->getKey(), 'ended', $tooLong))
        ->toThrow(ValidationException::class);
});
