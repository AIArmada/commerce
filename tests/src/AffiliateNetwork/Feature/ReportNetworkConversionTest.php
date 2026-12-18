<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\ExternalServiceEvidenceVerifier;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\CommercialEventIdentity;
use AIArmada\AffiliateNetwork\Data\ExternalServiceSubject;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Data\VerifiedExternalServiceEvidence;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedCorrection;
use AIArmada\AffiliateNetwork\Data\VerifiedManagedEvent;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\AdjustNetworkConversionController;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\ReportNetworkConversionController;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\VoidNetworkConversionController;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\FinalizeNetworkAttribution;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\ConfigureCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\EntryPoints\Jobs\DeliverCreatorPostbackJob;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\PromotionRedemptionVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedInvoiceAllocation;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedPromotionRedemption;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventPosting;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Actions\VoidAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function postbackRequest(array $payload, ?string $token): Request
{
    $server = $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : [];
    $payload = array_merge([
        'engine_touch_at' => null,
        'network_clicked_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        'occurred_at' => CarbonImmutable::now()->toIso8601String(),
    ], $payload);

    $decision = AttributionDecision::resolve(
        isset($payload['engine_touch_at']) ? CarbonImmutable::parse($payload['engine_touch_at']) : null,
        CarbonImmutable::parse($payload['network_clicked_at']),
        true,
    );

    $payload += [
        'attribution_winner' => $decision->winner,
        'attribution_decision_reason' => $decision->reason,
    ];

    if (! in_array($payload['external_reference'] ?? '', ['MANAGED-TIE', 'MANAGED-TIE-2', 'CHECKOUT-LEG-DUPLICATE', 'CHECKOUT-LEG-ALIAS', 'REGISTRATION-LINE-ORDER', 'REGISTRATION-LINE-ALIAS', 'MISSING-EXTERNAL-EVIDENCE', 'MANAGED-REDEMPTION', 'MANAGED-REDEMPTION-2', 'MANAGED-PASS', 'MANAGED-PASS-2'], true)) {
        $payload += [
            'commission_minor' => (int) round(($payload['revenue_minor'] ?? 0) * 0.15),
            'commission_currency' => 'MYR',
            'commission_evidence_reference' => 'EVID-' . ($payload['external_reference'] ?? 'unknown'),
        ];
    }

    return Request::create('/api/affiliate-network/conversions', 'POST', $payload, [], [], $server);
}

function reportConversion(array $payload, ?string $token): JsonResponse
{
    return app()->call(ReportNetworkConversionController::class, [
        'request' => postbackRequest($payload, $token),
    ]);
}

function postbackFixtures(string $domain, int $rateBp = 1500, ?User $owner = null): array
{
    $createFixtures = static function () use ($domain, $owner, $rateBp): array {
        $siteFactory = AffiliateSite::factory()->verified();

        if ($owner !== null) {
            $siteFactory = $siteFactory->forOwner($owner);
        }

        $site = $siteFactory->create([
            'domain' => $domain,
            'catalog_token_encrypted' => encrypt('site-secret'),
        ]);

        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => $rateBp,
            'rate_fixed_minor' => null,
            'currency' => 'MYR',
        ]);

        $affiliateAttributes = [
            'code' => 'POSTBACK' . uniqid(),
            'handle' => 'postback-' . uniqid(),
            'name' => 'Postback Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ];

        if ($owner !== null) {
            $affiliateAttributes['owner_type'] = $owner->getMorphClass();
            $affiliateAttributes['owner_id'] = (string) $owner->getKey();
            $affiliate = Affiliate::forceCreate($affiliateAttributes);
        } else {
            $affiliate = Affiliate::create($affiliateAttributes);
        }

        $link = AffiliateOfferLink::factory()
            ->forOffer($offer)
            ->forAffiliateId((string) $affiliate->getKey())
            ->create(['currency' => 'MYR']);

        return [$site, $offer, $affiliate, $link];
    };

    return $owner !== null
        ? OwnerContext::withOwner($owner, $createFixtures)
        : $createFixtures();
}

describe('ReportNetworkConversionController', function (): void {
    test('rejects external outcomes without an explicit commission and evidence reference', function (): void {
        [, , , $link] = postbackFixtures('missing-external-evidence.example');

        $response = reportConversion([
            'site' => 'missing-external-evidence.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'MISSING-EXTERNAL-EVIDENCE',
            'revenue_minor' => 10000,
            'currency' => 'MYR',
        ], 'site-secret');

        expect($response->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse();
    });

    test('records counters and ledger conversion for valid site credentials', function (): void {
        [$site, $offer, $affiliate, $link] = postbackFixtures('postback.example');

        $response = reportConversion([
            'site' => 'postback.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-1',
            'revenue_minor' => 89900,
            'engine_touch_at' => null,
            'currency' => 'MYR',
        ], 'site-secret');

        expect($response->getStatusCode())->toBe(200);

        $payload = $response->getData(true);

        expect($payload['duplicate'])->toBeFalse()
            ->and($payload['conversion']['commissionMinor'])->toBe(13485)
            ->and(NetworkConversionLeg::query()->sole()->status)->toBe(LegStatus::Posted)
            ->and($payload['conversion']['affiliateId'])->toBe((string) $affiliate->getKey())
            ->and($payload['conversion']['externalReference'])->toBe('ORDER-1')
            ->and($payload['conversion']['metadata']['attribution_winner'])->toBe('network')
            ->and($payload['decision'])->toBe(['attribution_winner' => 'network', 'attribution_decision_reason' => 'engine_unattributed'])
            ->and($link->fresh()->conversions)->toBe(1)
            ->and($link->fresh()->revenue)->toBe(89900)
            ->and(AffiliateConversion::where('external_reference', 'ORDER-1')->count())->toBe(1);
    });

    test('rejects a coupon belonging to a different creator on the same merchant site', function (): void {
        [, $offer, , $link] = postbackFixtures('conflicting-attribution.example');
        [, , $other] = postbackFixtures('other-attribution.example');
        $offer->update(['requires_approval' => false]);
        $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $other->getKey(), 'OTHER-CREATOR');

        $response = reportConversion([
            'site' => 'conflicting-attribution.example',
            'link_code' => $link->link->slug,
            'coupon_code' => $coupon->code,
            'external_reference' => 'CONFLICTING-ATTRIBUTION',
            'revenue_minor' => 5000,
        ], 'site-secret');

        expect($response->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($link->fresh()->conversions)->toBe(0);
    });

    test('redeliveries return existing state without touching counters', function (): void {
        [$site, $offer, $affiliate, $link] = postbackFixtures('redeliver.example');

        $payload = [
            'site' => 'redeliver.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-9',
            'revenue_minor' => 5000,
            'occurred_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $first = reportConversion($payload, 'site-secret');
        expect($first->getData(true)['duplicate'])->toBeFalse();
        $second = reportConversion($payload, 'site-secret');
        expect($second->getData(true)['duplicate'])->toBeTrue();

        expect(reportConversion(array_merge($payload, ['revenue_minor' => 6000]), 'site-secret')->getStatusCode())->toBe(409)
            ->and($link->fresh()->conversions)->toBe(1)
            ->and(AffiliateConversion::where('external_reference', 'ORDER-9')->count())->toBe(1);
    });

    test('independently correlated native orders cannot be posted remotely and replay the finalized decision', function (): void {
        config(['affiliate-network.checkout.enabled' => true]);
        [$site, $offer, $affiliate] = postbackFixtures('checkout-leg-duplicate.example');
        $offer->update(['requires_approval' => false]);
        manageNetworkOffer($offer, $affiliate);
        $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());
        $clickedAt = CarbonImmutable::now()->subMinutes(3);
        $click = LinkClick::create([
            'link_id' => $link->link_id,
            'subject_type' => $link->link->subject_type,
            'subject_id' => $link->canonical_tracking_link_id,
            'occurred_at' => $clickedAt,
            'is_bot' => false,
        ]);
        $externalReference = 'CHECKOUT-LEG-DUPLICATE';
        $snapshot = [
            'link_code' => (string) $link->trackedSlug(),
            'affiliate_id' => (string) $link->affiliate_id,
            'offer_id' => (string) $link->offer_id,
            'clicked_at' => $clickedAt->toIso8601String(),
            'click_id' => $click->id,
            'site_id' => $link->site_id,
        ];
        $snapshot['signature'] = AttributionCookie::signature($snapshot);
        $order = Order::factory()->paid()->create([
            'order_number' => $externalReference,
            'metadata' => ['network_attribution' => $snapshot],
        ]);
        $event = new CommissionAttributionRequired($order);
        $payload = [
            'site' => $site->domain,
            'link_code' => $link->link->slug,
            'external_reference' => $externalReference,
            'revenue_minor' => (int) $order->grand_total,
            'occurred_at' => $order->paid_at->toIso8601String(),
            'currency' => $order->currency,
            'engine_touch_at' => $clickedAt->subMinute()->toIso8601String(),
            'network_clicked_at' => $clickedAt->toIso8601String(),
            'network_click_id' => $click->id,
        ];
        $localOrderId = (string) $order->getKey();
        $verifiedOrderId = $localOrderId;
        $verifiedEngineTouch = $clickedAt;
        $providerEventId = 'native-economic-event';
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->andReturnUsing(function (string $scope, string $reference, string $type) use ($order, $click, &$verifiedOrderId, &$verifiedEngineTouch, &$providerEventId): VerifiedMerchantEvent {
            return new VerifiedMerchantEvent(
                provider: 'test-source',
                providerEventId: $providerEventId,
                scopeReference: $scope,
                externalReference: $reference,
                eventType: $type,
                revenueMinor: (int) $order->grand_total,
                currency: $order->currency,
                occurredAt: CarbonImmutable::instance($order->paid_at),
                engineTouchAt: $verifiedEngineTouch,
                networkClickId: $click->id,
                localOrderId: $verifiedOrderId,
            );
        });
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409)
            ->and(reportConversion([...$payload, 'external_reference' => 'CHECKOUT-LEG-ALIAS'], 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->exists())->toBeFalse();

        app(RecordProvisionalNetworkConversion::class)->handle($event);
        $provisional = NetworkConversionLeg::query()->sole();

        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409);

        $metadata = $order->fresh()->metadata;
        $metadata['engine_touch_at'] = $clickedAt->toIso8601String();
        $metadata['attribution_winner'] = 'engine';
        $metadata['attribution_decision_reason'] = 'last_touch';
        $order->update(['metadata' => $metadata]);
        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        $finalized = $provisional->fresh();
        $verifiedOrderId = null;
        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409)
            ->and(reportConversion([...$payload, 'external_reference' => 'CHECKOUT-LEG-ALIAS'], 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);

        $verifiedOrderId = (string) Order::factory()->paid()->create()->getKey();
        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409);

        $verifiedOrderId = $localOrderId;
        $providerEventId = 'contradictory-source-event';
        $verifiedEngineTouch = $clickedAt->addSecond();

        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409)
            ->and(reportConversion([...$payload, 'external_reference' => 'CHECKOUT-LEG-ALIAS'], 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);

        $providerEventId = 'native-economic-event';
        $verifiedEngineTouch = $clickedAt;
        $duplicate = reportConversion($payload, 'site-secret')->getData(true);
        $alias = reportConversion([...$payload, 'external_reference' => 'CHECKOUT-LEG-ALIAS'], 'site-secret')->getData(true);

        expect($finalized->status)->toBe(LegStatus::Superseded)
            ->and($finalized->commission_minor)->toBe(0)
            ->and($finalized->payout_minor)->toBe(0)
            ->and($finalized->metadata['attribution_winner'])->toBe('engine')
            ->and($finalized->metadata['attribution_decision_reason'])->toBe('last_touch')
            ->and($duplicate['duplicate'])->toBeTrue()
            ->and($duplicate['decision'])->toBe(['attribution_winner' => 'engine', 'attribution_decision_reason' => 'last_touch'])
            ->and($alias['duplicate'])->toBeTrue()
            ->and($alias['conversion']['id'])->toBe($finalized->id)
            ->and(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(AffiliateConversion::query()->exists())->toBeFalse()
            ->and(reportConversion([...$payload, 'external_reference' => 'CHECKOUT-LEG-ALIAS', 'sub_id' => 'changed-sub'])->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);
    });

    test('registration-line entitlement cannot be replaced by native order or remote network attribution', function (): void {
        config(['affiliate-network.checkout.enabled' => true]);
        [$site, $offer, $affiliate] = postbackFixtures('registration-line.example');
        $offer->update(['requires_approval' => false]);
        manageNetworkOffer($offer, $affiliate);
        $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());
        $clickedAt = CarbonImmutable::now()->subMinutes(3);
        $click = LinkClick::create([
            'link_id' => $link->link_id,
            'subject_type' => $link->link->subject_type,
            'subject_id' => $link->canonical_tracking_link_id,
            'occurred_at' => $clickedAt,
            'is_bot' => false,
        ]);
        $snapshot = [
            'link_code' => (string) $link->trackedSlug(),
            'affiliate_id' => (string) $link->affiliate_id,
            'offer_id' => (string) $link->offer_id,
            'clicked_at' => $clickedAt->toIso8601String(),
            'click_id' => $click->id,
            'site_id' => $link->site_id,
        ];
        $snapshot['signature'] = AttributionCookie::signature($snapshot);
        $order = Order::factory()->paid()->create([
            'order_number' => 'REGISTRATION-LINE-ORDER',
            'metadata' => [
                'network_attribution' => $snapshot,
                'payment_data' => ['affiliate_commission' => ['strategy' => 'registration_lines']],
            ],
        ]);
        $payload = [
            'site' => $site->domain,
            'link_code' => $link->link->slug,
            'external_reference' => $order->order_number,
            'revenue_minor' => (int) $order->grand_total,
            'occurred_at' => $order->paid_at->toIso8601String(),
            'currency' => $order->currency,
            'network_clicked_at' => $clickedAt->toIso8601String(),
            'network_click_id' => $click->id,
        ];
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->andReturnUsing(fn (string $scope, string $reference, string $type): VerifiedMerchantEvent => new VerifiedMerchantEvent(
            provider: 'test-source',
            providerEventId: 'registration-line-economic-event',
            scopeReference: $scope,
            externalReference: $reference,
            eventType: $type,
            revenueMinor: (int) $order->grand_total,
            currency: $order->currency,
            occurredAt: CarbonImmutable::instance($order->paid_at),
            engineTouchAt: null,
            networkClickId: $click->id,
            localOrderId: (string) $order->getKey(),
        ));
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409);

        app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
        app(FinalizeNetworkAttribution::class)->handle(new CommissionAttributionRequired($order->fresh()));

        expect(reportConversion([...$payload, 'external_reference' => 'REGISTRATION-LINE-ALIAS'], 'site-secret')->getStatusCode())->toBe(409)
            ->and($order->fresh()->metadata['network_attribution'])->toEqual($snapshot)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->exists())->toBeFalse()
            ->and($link->fresh()->conversions)->toBe(0);
    });

    test('profile-less merchant postback returns a clear 422 requirement', function (): void {
        config([
            'affiliate-network.owner.enabled' => false,
            'affiliates.owner.enabled' => false,
        ]);

        $actor = User::query()->create([
            'name' => 'Postback Profileless Creator',
            'email' => 'postback-profileless-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $site = AffiliateSite::factory()->verified()->create([
            'domain' => 'profileless-postback.example',
            'catalog_token_encrypted' => encrypt('site-secret'),
        ]);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'requires_approval' => false,
        ]);
        $link = AffiliateOfferLink::factory()
            ->forOffer($offer)
            ->forAffiliateId((string) $actor->getKey())
            ->create(['currency' => 'MYR']);

        config([
            'affiliate-network.owner.enabled' => true,
            'affiliates.owner.enabled' => true,
        ]);

        $response = OwnerContext::withOwner($actor, fn () => reportConversion([
            'site' => 'profileless-postback.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'PROFILELESS-POSTBACK-ORDER',
            'revenue_minor' => 5000,
        ], 'site-secret'));
        $payload = $response->getData(true);

        expect($response->getStatusCode())->toBe(422)
            ->and($payload['error'])->toBe('affiliate_profile_required')
            ->and($payload['message'])->toContain('Complete affiliate registration')
            ->and(NetworkConversionLeg::query()->withoutOwnerScope()->exists())->toBeFalse()
            ->and($link->fresh()->conversions)->toBe(0);
    });

    test('network wins when its click is newer than the merchant engine touch', function (): void {
        [, , , $link] = postbackFixtures('network-wins.example');
        $networkClickedAt = CarbonImmutable::now()->subMinutes(2);
        $engineTouchAt = $networkClickedAt->subSecond();

        $payload = reportConversion([
            'site' => 'network-wins.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-NETWORK-WINS',
            'revenue_minor' => 5000,
            'engine_touch_at' => $engineTouchAt->toIso8601String(),
            'network_clicked_at' => $networkClickedAt->toIso8601String(),
        ], 'site-secret')->getData(true);

        expect($payload['decision'])->toBe(['attribution_winner' => 'network', 'attribution_decision_reason' => 'network_last_touch'])
            ->and($payload['conversion']['status'])->toBe(LegStatus::Posted->value)
            ->and(NetworkConversionLeg::query()->sole()->metadata['attribution_winner'])->toBe('network');
    });

    test('managed program uses the Affiliates decision instead of a merchant asserted winner', function (): void {
        [$site, $offer, $affiliate] = postbackFixtures('managed-decision.example');
        $offer->update(['requires_approval' => false]);
        manageNetworkOffer($offer, $affiliate);
        $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());
        $touch = CarbonImmutable::now()->subMinute()->toIso8601String();
        $click = LinkClick::create([
            'link_id' => $link->link_id,
            'subject_type' => $link->link->subject_type,
            'subject_id' => $link->canonical_tracking_link_id,
            'occurred_at' => CarbonImmutable::parse($touch),
            'is_bot' => false,
        ]);

        $occurredAt = CarbonImmutable::now()->startOfSecond();
        $payload = [
            'site' => 'managed-decision.example',
            'occurred_at' => $occurredAt->toIso8601String(),
            'currency' => 'MYR',
            'link_code' => $link->link->slug,
            'external_reference' => 'MANAGED-TIE',
            'revenue_minor' => 5000,
            'engine_touch_at' => $touch,
            'network_clicked_at' => $touch,
            'attribution_winner' => 'network',
            'attribution_decision_reason' => 'merchant_claim',
        ];

        expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse();
        $click->update(['is_bot' => true]);
        expect(reportConversion([...$payload, 'network_click_id' => $click->id], 'site-secret')->getStatusCode())->toBe(422);
        $click->update(['is_bot' => false]);

        expect(reportConversion([...$payload, 'network_click_id' => $click->id], 'site-secret')->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse();

        $evidence = new VerifiedMerchantEvent(
            provider: 'test-source',
            providerEventId: 'merchant-event-tie',
            scopeReference: $site->id,
            externalReference: 'MANAGED-TIE',
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $occurredAt,
            engineTouchAt: CarbonImmutable::parse($touch),
            networkClickId: $click->id,
        );
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $replayEvidence = $evidence;
        $verifier->shouldReceive('verify')->with($site->id, 'MANAGED-TIE', 'purchase')->times(7)->andReturnUsing(function () use (&$replayEvidence): VerifiedMerchantEvent {
            return $replayEvidence;
        });
        $verifier->shouldReceive('verify')->with($site->id, 'MANAGED-TIE-2', 'purchase')->once()->andReturn(new VerifiedMerchantEvent(
            provider: $evidence->provider,
            providerEventId: $evidence->providerEventId,
            scopeReference: $site->id,
            externalReference: 'MANAGED-TIE-2',
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $occurredAt,
            engineTouchAt: CarbonImmutable::parse($touch),
            networkClickId: $click->id,
        ));
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

        expect(reportConversion([...$payload, 'network_click_id' => $click->id, 'revenue_minor' => 5001], 'site-secret')->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse();

        $otherClick = LinkClick::create([
            'link_id' => $link->link_id,
            'subject_type' => $link->link->subject_type,
            'subject_id' => $link->canonical_tracking_link_id,
            'occurred_at' => CarbonImmutable::parse($touch),
            'is_bot' => false,
        ]);
        expect(reportConversion([...$payload, 'network_click_id' => $otherClick->id], 'site-secret')->getStatusCode())->toBe(422)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse();

        $sourceEvidence = new VerifiedManagedEvent(
            $evidence->provider,
            $evidence->providerEventId,
            $site->id,
            'MANAGED-TIE',
            'purchase',
            5000,
            'MYR',
            $occurredAt,
            CarbonImmutable::parse($touch),
            $click->id,
            null,
        );

        app(ProgramAttributionAuthority::class)->verifyManagedEvent($site->id, 'MANAGED-TIE', 'purchase', 5000, 'MYR', $occurredAt, $click->id, null);

        expect(fn () => app(RecordNetworkConversion::class)->execute(
            offerId: $offer->id,
            affiliateId: $affiliate->id,
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'MANAGED-TIE',
            status: LegStatus::Posted,
            linkId: $link->id,
            occurredAt: $occurredAt,
            verifiedClickId: $click->id,
            sourceEvidence: $sourceEvidence,
        ))->toThrow(InvalidArgumentException::class, 'Managed conversion status conflicts with the authoritative attribution decision.')
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->exists())->toBeFalse();

        $response = reportConversion([...$payload, 'network_click_id' => $click->id, 'engine_touch_at' => null], 'site-secret');

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getData(true)['decision'])->toBe([
                'attribution_winner' => 'engine',
                'attribution_decision_reason' => AttributionDecision::resolve(CarbonImmutable::parse($touch), CarbonImmutable::parse($touch), true)->reason,
            ])
            ->and(NetworkConversionLeg::query()->sole()->status)->toBe(LegStatus::Superseded)
            ->and(NetworkConversionLeg::query()->sole()->verified_click_id)->toBe($click->id)
            ->and(NetworkConversionLeg::query()->sole()->source_event_key)->not->toBeNull()
            ->and(NetworkConversionLeg::query()->sole()->metadata['source_event_evidence']['provider_event_id'])->toBe('merchant-event-tie')
            ->and(MerchantEventPosting::query()->sole()->route)->toBe('engine')
            ->and(AffiliateConversion::query()->exists())->toBeFalse();

        expect(reportConversion([...$payload, 'network_click_id' => $click->id], 'site-secret')->getData(true)['duplicate'])->toBeTrue()
            ->and(reportConversion([...$payload, 'network_click_id' => $click->id, 'external_reference' => 'MANAGED-TIE-2'], 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);

        $replayEvidence = new VerifiedMerchantEvent(
            provider: $evidence->provider,
            providerEventId: $evidence->providerEventId,
            scopeReference: $site->id,
            externalReference: 'MANAGED-TIE',
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $occurredAt,
            engineTouchAt: CarbonImmutable::parse($touch),
            networkClickId: $click->id,
            localOrderId: (string) Order::factory()->paid()->create()->getKey(),
        );

        $failures = IntegrationHealthSignal::query()->where('site_id', $site->id)
            ->where('kind', 'request')->where('status', 'failed')->where('reference', 'report:conflict');
        $beforeFailures = $failures->count();
        expect(reportConversion([...$payload, 'network_click_id' => $click->id], 'site-secret')->getStatusCode())->toBe(409)
            ->and($failures->count())->toBe($beforeFailures + 1);

        $replayEvidence = new VerifiedMerchantEvent(
            provider: $evidence->provider,
            providerEventId: 'different-provider-event',
            scopeReference: $site->id,
            externalReference: 'MANAGED-TIE',
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $occurredAt,
            engineTouchAt: CarbonImmutable::parse($touch),
            networkClickId: $click->id,
        );

        $beforeFailures = $failures->count();
        $beforeLeg = NetworkConversionLeg::query()->sole()->getAttributes();
        $beforePosting = MerchantEventPosting::query()->sole()->getAttributes();

        expect(reportConversion([...$payload, 'network_click_id' => $click->id], 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(AffiliateConversion::query()->exists())->toBeFalse()
            ->and($failures->count())->toBe($beforeFailures + 1)
            ->and(NetworkConversionLeg::query()->sole()->getAttributes())->toBe($beforeLeg)
            ->and(MerchantEventPosting::query()->sole()->getAttributes())->toBe($beforePosting);
    });

    test('engine wins ties and supersedes the network leg without payable balance or fulfillment', function (): void {
        [, , , $link] = postbackFixtures('engine-wins.example');
        $touchAt = CarbonImmutable::now()->subMinutes(2);

        $payload = reportConversion([
            'site' => 'engine-wins.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-ENGINE-WINS',
            'revenue_minor' => 7000,
            'engine_touch_at' => $touchAt->toIso8601String(),
            'network_clicked_at' => $touchAt->toIso8601String(),
        ], 'site-secret')->getData(true);
        $leg = NetworkConversionLeg::query()->sole();
        $balances = app(CreatorCommercialSummaryQuery::class)->for((string) $link->affiliate_id);

        expect($payload['decision'])->toBe(['attribution_winner' => 'engine', 'attribution_decision_reason' => 'last_touch'])
            ->and($leg->status)->toBe(LegStatus::Superseded)
            ->and($leg->commission_minor)->toBe(0)
            ->and($leg->payout_minor)->toBe(0)
            ->and($leg->metadata['attribution_winner'])->toBe('engine')
            ->and($leg->metadata['attribution_decision_reason'])->toBe('last_touch')
            ->and($link->fresh()->conversions)->toBe(1)
            ->and($link->fresh()->revenue)->toBe(7000)
            ->and($balances['MYR']->postFulfillmentReversalMinor)->toBe(0)
            ->and($balances['MYR']->unfulfilledMinor)->toBe(0)
            ->and($leg->metadata['fulfilled'] ?? null)->toBeNull()
            ->and(AffiliateConversion::where('external_reference', 'ORDER-ENGINE-WINS')->exists())->toBeFalse();
    });

    test('redelivery keeps the first decision when reported touch times change', function (): void {
        [, , , $link] = postbackFixtures('decision-redeliver.example');
        $networkClickedAt = CarbonImmutable::now()->subMinutes(3);

        $occurredAt = CarbonImmutable::now()->toIso8601String();

        $first = reportConversion([
            'site' => 'decision-redeliver.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-FIRST-DECISION',
            'revenue_minor' => 2500,
            'occurred_at' => $occurredAt,
            'engine_touch_at' => $networkClickedAt->subMinute()->toIso8601String(),
            'network_clicked_at' => $networkClickedAt->toIso8601String(),
        ], 'site-secret')->getData(true);

        $redelivery = reportConversion([
            'site' => 'decision-redeliver.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-FIRST-DECISION',
            'revenue_minor' => 2500,
            'occurred_at' => $occurredAt,
            'engine_touch_at' => $networkClickedAt->addMinute()->toIso8601String(),
            'network_clicked_at' => $networkClickedAt->toIso8601String(),
        ], 'site-secret')->getData(true);

        expect($first['decision'])->toBe(['attribution_winner' => 'network', 'attribution_decision_reason' => 'network_last_touch'])
            ->and($redelivery['duplicate'])->toBeTrue()
            ->and($redelivery['conversion']['status'])->toBe(LegStatus::Posted->value)
            ->and($link->fresh()->conversions)->toBe(1)
            ->and($link->fresh()->revenue)->toBe(2500);
    });

    test('rejects reported touches more than five minutes in the future', function (): void {
        [, , , $link] = postbackFixtures('future-touch.example');

        foreach (['engine_touch_at', 'network_clicked_at'] as $field) {
            $payload = [
                'site' => 'future-touch.example',
                'link_code' => $link->link->slug,
                'external_reference' => 'ORDER-FUTURE-' . $field,
                'revenue_minor' => 2500,
                'engine_touch_at' => null,
                'network_clicked_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
            ];
            $payload[$field] = CarbonImmutable::now()->addMinutes(6)->toIso8601String();

            expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(422);
        }

        expect(NetworkConversionLeg::query()->count())->toBe(0)
            ->and($link->fresh()->conversions)->toBe(0);
    });

    test('requires both touch fields in the remote contract', function (): void {
        [, , , $link] = postbackFixtures('required-touch.example');
        $payload = [
            'site' => 'required-touch.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-MISSING-TOUCH',
            'revenue_minor' => 100,
        ];

        expect(fn () => app()->call(ReportNetworkConversionController::class, [
            'request' => Request::create('/api/affiliate-network/conversions', 'POST', $payload, [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer site-secret',
            ]),
        ]))->toThrow(ValidationException::class)
            ->and($link->fresh()->conversions)->toBe(0);
    });

    test('site credential lookup works before a request owner is resolved', function (): void {
        config()->set('affiliate-network.owner.enabled', true);
        config()->set('affiliates.owner.enabled', true);

        $creator = User::query()->create([
            'name' => 'Postback Creator Owner',
            'email' => 'postback-creator-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        $requestOwner = User::query()->create([
            'name' => 'Postback Request Owner',
            'email' => 'postback-request-' . uniqid() . '@example.com',
            'password' => 'secret',
        ]);
        [$site, $offer, $affiliate, $link] = postbackFixtures('owner-postback.example', owner: $creator);

        $response = OwnerContext::withOwner($requestOwner, fn () => reportConversion([
            'site' => 'owner-postback.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'OWNER-ORDER-1',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
        ], 'site-secret'));

        $conversion = OwnerContext::withOwner(null, fn (): ?AffiliateConversion => AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('external_reference', 'OWNER-ORDER-1')
            ->first());
        $freshLink = OwnerContext::withOwner($creator, fn (): ?AffiliateOfferLink => AffiliateOfferLink::query()
            ->whereKey($link->getKey())
            ->first());

        expect($response->getStatusCode())->toBe(200)
            ->and($freshLink?->conversions)->toBe(1)
            ->and($conversion)->toBeInstanceOf(AffiliateConversion::class)
            ->and($conversion->owner_id)->toBe((string) $creator->getKey());
    });

    test('rejects bad credentials and foreign links', function (): void {
        [$site, $offer, $affiliate, $link] = postbackFixtures('secure.example');

        $payload = [
            'site' => 'secure.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-X',
            'revenue_minor' => 100,
        ];

        expect(reportConversion($payload, 'wrong')->getStatusCode())->toBe(401);
        expect(reportConversion($payload, null)->getStatusCode())->toBe(401);

        AffiliateSite::factory()->verified()->create([
            'domain' => 'other.example',
            'catalog_token_encrypted' => encrypt('other-secret'),
        ]);

        $foreign = array_merge($payload, ['site' => 'other.example']);

        expect(reportConversion($foreign, 'other-secret')->getStatusCode())->toBe(404);
        expect($link->fresh()->conversions)->toBe(0);
    });
});

test('merchant postbacks preserve the transaction instant and reject conflicting replay times', function (): void {
    [, , , $link] = postbackFixtures('occurrence-replay.example');
    $at = CarbonImmutable::now()->subMinute()->startOfSecond();
    $payload = [
        'site' => 'occurrence-replay.example',
        'link_code' => $link->link->slug,
        'external_reference' => 'ORDER-OCCURRENCE',
        'revenue_minor' => 10000,
        'currency' => 'MYR',
        'network_clicked_at' => $at->subMinute()->toIso8601String(),
        'occurred_at' => $at->toIso8601String(),
    ];

    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(200)
        ->and(NetworkConversionLeg::query()->sole()->occurred_at->equalTo($at))->toBeTrue()
        ->and(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
        ->and(reportConversion(array_replace($payload, ['occurred_at' => $at->addSecond()->toIso8601String()]), 'site-secret')->getStatusCode())->toBe(409);
});

test('managed coupon redemption requires independent single-use evidence and preserves canonical code identity', function (): void {
    [$site, $offer, $affiliate] = postbackFixtures('managed-redemption.example');
    $offer->update(['requires_approval' => false]);
    manageNetworkOffer($offer, $affiliate);
    $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'MANAGED-CODE');
    $at = CarbonImmutable::now()->startOfSecond();

    $payload = [
        'site' => 'managed-redemption.example',
        'coupon_code' => $coupon->code,
        'external_reference' => 'MANAGED-REDEMPTION',
        'revenue_minor' => 5000,
        'currency' => 'MYR',
        'network_clicked_at' => $at->toIso8601String(),
        'occurred_at' => $at->toIso8601String(),
        'redemption_reference' => 'proof-1',
    ];

    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(422)
        ->and(NetworkConversionLeg::query()->count())->toBe(0);

    $verified = fn (string $reference, string $order): VerifiedPromotionRedemption => new VerifiedPromotionRedemption(
        provider: 'test-provider',
        providerRedemptionId: 'single-redemption',
        evidenceReference: $reference,
        promotionCodeId: (string) $coupon->canonical_promotion_code_id,
        scopeReference: (string) $site->getKey(),
        programId: (string) $offer->fresh()->managed_program_id,
        affiliateId: (string) $affiliate->getKey(),
        externalReference: $order,
        eventType: 'purchase',
        revenueMinor: 5000,
        currency: 'MYR',
        occurredAt: $at,
        redeemedAt: $at,
    );

    $verifier = Mockery::mock(PromotionRedemptionVerifier::class);
    $verifier->shouldReceive('verify')->with((string) $site->getKey(), 'proof-1')->twice()->andReturn($verified('proof-1', 'MANAGED-REDEMPTION'));
    $verifier->shouldReceive('verify')->with((string) $site->getKey(), 'proof-2')->once()->andReturn($verified('proof-2', 'MANAGED-REDEMPTION-2'));
    app()->instance(PromotionRedemptionVerifier::class, $verifier);

    $source = Mockery::mock(MerchantEventEvidenceVerifier::class);
    foreach (['MANAGED-REDEMPTION' => 'proof-1', 'MANAGED-REDEMPTION-2' => 'proof-2'] as $reference => $redemptionReference) {
        $source->shouldReceive('verify')->with($site->id, $reference, 'purchase')->times($reference === 'MANAGED-REDEMPTION' ? 2 : 1)->andReturn(new VerifiedMerchantEvent(
            provider: 'test-source',
            providerEventId: $reference,
            scopeReference: $site->id,
            externalReference: $reference,
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $at,
            engineTouchAt: null,
            redemptionReference: $redemptionReference,
        ));
    }
    app()->instance(MerchantEventEvidenceVerifier::class, $source);

    expect(reportConversion([...$payload, 'revenue_minor' => 6000], 'site-secret')->getStatusCode())->toBe(422);
    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(200)
        ->and(NetworkConversionLeg::query()->sole()->canonical_promotion_code_id)->toBe($coupon->canonical_promotion_code_id)
        ->and(AffiliateConversion::query()->sole()->affiliate_promotion_code_id)->toBe($coupon->canonical_promotion_code_id)
        ->and(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
        ->and(reportConversion([...$payload, 'redemption_reference' => 'changed'], 'site-secret')->getStatusCode())->toBe(409)
        ->and(reportConversion([...$payload, 'external_reference' => 'MANAGED-REDEMPTION-2', 'redemption_reference' => 'proof-2'], 'site-secret')->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->count())->toBe(1);
});

test('managed promotion passes accept one verified event and never make a scan payable', function (): void {
    [$site, $offer, $affiliate] = postbackFixtures('managed-pass.example');
    $offer->update(['requires_approval' => false]);
    manageNetworkOffer($offer, $affiliate);
    $pass = app(AssignOfferCoupon::class)->issuePass($offer->id, $affiliate->id, CarbonImmutable::now()->addHour());
    $at = CarbonImmutable::now()->startOfSecond();

    expect(NetworkConversionLeg::query()->exists())->toBeFalse()
        ->and(AffiliateConversion::query()->exists())->toBeFalse();

    $redemptionVerifier = Mockery::mock(PromotionRedemptionVerifier::class);
    $sourceVerifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
    foreach (['MANAGED-PASS' => 'pass-proof-1', 'MANAGED-PASS-2' => 'pass-proof-2'] as $reference => $proof) {
        $redemptionVerifier->shouldReceive('verify')->with($site->id, $proof)->once()->andReturn(new VerifiedPromotionRedemption(
            provider: 'test-redemption',
            providerRedemptionId: $proof,
            evidenceReference: $proof,
            promotionCodeId: (string) $pass->canonical_promotion_code_id,
            scopeReference: $site->id,
            programId: (string) $offer->managed_program_id,
            affiliateId: $affiliate->id,
            externalReference: $reference,
            eventType: 'purchase',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $at,
            redeemedAt: $at,
        ));
    }
    $sourceVerifier->shouldReceive('verify')->with($site->id, 'MANAGED-PASS', 'purchase')->twice()->andReturn(new VerifiedMerchantEvent(
        provider: 'test-source',
        providerEventId: 'pass-event-1',
        scopeReference: $site->id,
        externalReference: 'MANAGED-PASS',
        eventType: 'purchase',
        revenueMinor: 5000,
        currency: 'MYR',
        occurredAt: $at,
        engineTouchAt: null,
        redemptionReference: 'pass-proof-1',
    ));
    app()->instance(PromotionRedemptionVerifier::class, $redemptionVerifier);
    app()->instance(MerchantEventEvidenceVerifier::class, $sourceVerifier);

    $payload = [
        'site' => $site->domain,
        'coupon_code' => $pass->code,
        'external_reference' => 'MANAGED-PASS',
        'revenue_minor' => 5000,
        'currency' => 'MYR',
        'network_clicked_at' => $at->toIso8601String(),
        'occurred_at' => $at->toIso8601String(),
        'redemption_reference' => 'pass-proof-1',
    ];

    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(200)
        ->and(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
        ->and(reportConversion([...$payload, 'external_reference' => 'MANAGED-PASS-2', 'redemption_reference' => 'pass-proof-2'], 'site-secret')->getStatusCode())->toBe(422)
        ->and(NetworkConversionLeg::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->count())->toBe(1);

    $posting = AffiliateConversion::query()->sole();
    $acceptedLeg = NetworkConversionLeg::query()->sole();
    $initialStatus = $posting->status::class;

    expect($posting->accepted_external_leg_id)->toBe($acceptedLeg->id)
        ->and(fn () => app(VoidAffiliateConversion::class)->handle($posting, 'unverified refund'))->toThrow(InvalidArgumentException::class, 'Network reversal requires an accepted commercial correction.')
        ->and(fn () => app(ReverseAffiliateConversion::class)->handle($posting, 'unverified refund'))->toThrow(InvalidArgumentException::class, 'Network reversal requires an accepted commercial correction.')
        ->and(fn () => app(MerchantLedger::class)->adjustPosted('marketplace', $site->id, 'MANAGED-PASS', 'FORGED', -500, -50, 'unverified adjustment'))->toThrow(InvalidArgumentException::class, 'Network adjustment requires an accepted commercial correction.')
        ->and($posting->fresh()->status::class)->toBe($initialStatus)
        ->and(AffiliateConversion::query()->count())->toBe(1)
        ->and(NetworkConversionLeg::query()->count())->toBe(1);

    $correction = [
        'site' => $site->domain,
        'coupon_code' => $pass->code,
        'external_reference' => 'MANAGED-PASS',
    ];
    $server = ['HTTP_AUTHORIZATION' => 'Bearer site-secret'];
    $adjust = fn (int $delta = -500) => app()->call(AdjustNetworkConversionController::class, [
        'request' => Request::create('/api/affiliate-network/conversions/adjust', 'POST', [
            ...$correction,
            'adjustment_reference' => 'PASS-ADJUST',
            'delta_revenue_minor' => $delta,
            'reason' => 'partial refund',
        ], [], [], $server),
    ]);
    expect($adjust()->getStatusCode())->toBe(422)
        ->and(NetworkConversionLeg::query()->count())->toBe(1);

    $corrections = Mockery::mock(MerchantCorrectionEvidenceVerifier::class);
    $corrections->shouldReceive('verify')->with($site->id, 'MANAGED-PASS', 'purchase', 'PASS-ADJUST', 'adjust')->twice()->andReturn(new VerifiedMerchantCorrection(
        provider: 'test-source',
        providerCorrectionId: 'pass-adjust-1',
        originalProvider: 'test-source',
        originalProviderEventId: 'pass-event-1',
        scopeReference: $site->id,
        externalReference: 'MANAGED-PASS',
        eventType: 'purchase',
        correctionReference: 'PASS-ADJUST',
        operation: 'adjust',
        previousRevenueMinor: 5000,
        newRevenueMinor: 4500,
        currency: 'MYR',
        occurredAt: $at,
    ));
    $corrections->shouldReceive('verify')->with($site->id, 'MANAGED-PASS', 'purchase', 'void', 'reverse')->once()->andReturn(new VerifiedMerchantCorrection(
        provider: 'test-source',
        providerCorrectionId: 'pass-void-1',
        originalProvider: 'test-source',
        originalProviderEventId: 'pass-event-1',
        scopeReference: $site->id,
        externalReference: 'MANAGED-PASS',
        eventType: 'purchase',
        correctionReference: 'void',
        operation: 'reverse',
        previousRevenueMinor: 4500,
        newRevenueMinor: 0,
        currency: 'MYR',
        occurredAt: $at,
    ));
    app()->instance(MerchantCorrectionEvidenceVerifier::class, $corrections);

    expect($adjust(-100)->getStatusCode())->toBe(422)
        ->and($adjust()->getStatusCode())->toBe(200)
        ->and($adjust()->getStatusCode())->toBe(200)
        ->and(NetworkConversionLeg::query()->count())->toBe(2);

    $root = NetworkConversionLeg::query()->whereNull('parent_leg_id')->sole();
    $changedAdjustment = new VerifiedManagedCorrection(
        'test-source',
        'pass-adjust-1',
        'test-source',
        'pass-event-1',
        $site->id,
        'MANAGED-PASS',
        'purchase',
        'PASS-ADJUST',
        'adjust',
        5000,
        4400,
        'MYR',
        $at,
    );

    expect(fn () => app(AdjustConversionLeg::class)->execute($root->id, 'PASS-ADJUST', -500, 'retry', sourceCorrection: $changedAdjustment))
        ->toThrow(InvalidArgumentException::class, 'Replay conflicts with recorded correction evidence.')
        ->and(NetworkConversionLeg::query()->count())->toBe(2);

    $reverse = fn () => app()->call(VoidNetworkConversionController::class, [
        'request' => Request::create('/api/affiliate-network/conversions/void', 'POST', [
            ...$correction,
            'reason' => 'refund',
        ], [], [], $server),
    ]);
    expect($reverse()->getStatusCode())->toBe(200)
        ->and($reverse()->getData(true)['duplicate'])->toBeTrue()
        ->and(NetworkConversionLeg::query()->where('status', LegStatus::Reversed)->count())->toBe(3);

    $changedReversal = new VerifiedManagedCorrection(
        'test-source',
        'pass-void-1',
        'test-source',
        'pass-event-1',
        $site->id,
        'MANAGED-PASS',
        'purchase',
        'void',
        'reverse',
        4400,
        0,
        'MYR',
        $at,
    );

    expect(fn () => app(ReverseConversionLeg::class)->execute($root->id, 'retry', $changedReversal))
        ->toThrow(InvalidArgumentException::class, 'Replay conflicts with recorded correction evidence.')
        ->and(NetworkConversionLeg::query()->count())->toBe(3);
});

test('managed invoice installments preserve the independently verified allocation cap', function (): void {
    [$site, $offer, $affiliate] = postbackFixtures('managed-invoice.example');
    $offer->update(['requires_approval' => false]);
    manageNetworkOffer($offer, $affiliate);
    $link = app(CreateOfferLink::class)->execute($offer->id, $affiliate->id);
    $touch = CarbonImmutable::now()->subMinute()->startOfSecond();
    $at = CarbonImmutable::now()->startOfSecond();
    $click = LinkClick::create([
        'link_id' => $link->link_id,
        'subject_type' => $link->link->subject_type,
        'subject_id' => $link->canonical_tracking_link_id,
        'occurred_at' => $touch,
        'is_bot' => false,
    ]);

    $events = [
        'INVOICE-DEPOSIT' => ['provider-a', 'deposit', 'allocation-1', 3000],
        'INVOICE-BALANCE' => ['provider-b', 'balance', 'allocation-2', 7000],
        'INVOICE-ALIAS' => ['provider-b', 'alias', 'allocation-1', 3000],
        'INVOICE-EXCESS' => ['provider-a', 'excess', 'allocation-3', 1],
    ];

    $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);

    foreach ($events as $reference => [$provider, $eventId, $allocation, $amount]) {
        $verifier->shouldReceive('verify')->with($site->id, $reference, 'installment_paid')->andReturn(new VerifiedMerchantEvent(
            provider: $provider,
            providerEventId: $eventId,
            scopeReference: $site->id,
            externalReference: $reference,
            eventType: 'installment_paid',
            revenueMinor: $amount,
            currency: 'MYR',
            occurredAt: $at,
            engineTouchAt: null,
            networkClickId: $click->id,
            invoiceAllocation: new VerifiedInvoiceAllocation('invoice-1', 'line-1', $allocation, $amount, $amount, 10000),
        ));
    }

    app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

    $report = fn (string $reference, int $amount): JsonResponse => reportConversion([
        'site' => $site->domain,
        'link_code' => $link->link->slug,
        'network_click_id' => $click->id,
        'external_reference' => $reference,
        'event_type' => 'installment_paid',
        'revenue_minor' => $amount,
        'currency' => 'MYR',
        'network_clicked_at' => $touch->toIso8601String(),
        'occurred_at' => $at->toIso8601String(),
        'commission_minor' => null,
        'commission_currency' => null,
        'commission_evidence_reference' => null,
    ], 'site-secret');

    $denied = $report('INVOICE-DEPOSIT', 3000);
    expect($denied->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->count())->toBe(0)
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $approval = Mockery::mock(VerifiedServiceAuthorization::class);
    $approval->shouldReceive('approvalReference')->with(Mockery::type(VerifiedMerchantEvent::class), 'network')->twice()->andReturn('approved-invoice-policy');
    app()->instance(VerifiedServiceAuthorization::class, $approval);

    expect($report('INVOICE-DEPOSIT', 3000)->getStatusCode())->toBe(200)
        ->and($report('INVOICE-DEPOSIT', 3000)->getData(true)['duplicate'])->toBeTrue()
        ->and($report('INVOICE-ALIAS', 3000)->getStatusCode())->toBe(409)
        ->and($report('INVOICE-BALANCE', 7000)->getStatusCode())->toBe(200)
        ->and($report('INVOICE-EXCESS', 1)->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->count())->toBe(2)
        ->and((int) NetworkConversionLeg::query()->sum('revenue_minor'))->toBe(10000)
        ->and(AffiliateConversion::query()->count())->toBe(2);

    foreach (NetworkConversionLeg::query()->get() as $leg) {
        expect($leg->status)->toBe(LegStatus::Posted)
            ->and($leg->metadata['source_event_evidence']['invoice_allocation_hash'])->toBeString()
            ->and(AffiliateConversion::query()->where('accepted_external_leg_id', $leg->id)->count())->toBe(1);
    }
});

test('mixed service evidence requires the independently resolved canonical winning route', function (bool $engineWins): void {
    OwnerContext::withOwner(null, function () use ($engineWins): void {
        [$site, $offer, $affiliate] = postbackFixtures('mixed-service.example');
        $offer->update(['requires_approval' => false]);
        manageNetworkOffer($offer, $affiliate);
        $link = app(CreateOfferLink::class)->execute($offer->id, $affiliate->id);
        $networkTouch = CarbonImmutable::now()->subMinute()->startOfSecond();
        $engineTouch = $engineWins ? $networkTouch->addSeconds(10) : $networkTouch->subSeconds(10);
        $at = CarbonImmutable::now()->startOfSecond();
        $click = LinkClick::create([
            'link_id' => $link->link_id,
            'subject_type' => $link->link->subject_type,
            'subject_id' => $link->canonical_tracking_link_id,
            'occurred_at' => $networkTouch,
            'is_bot' => false,
        ]);
        $attribution = AffiliateAttribution::query()->create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'affiliate_program_id' => $offer->managed_program_id,
            'subject_type' => 'service',
            'subject_key' => 'service-1',
            'cookie_value' => 'mixed-service',
            'cart_instance' => 'default',
            'last_referred_at' => $engineTouch,
        ]);
        $evidence = new VerifiedMerchantEvent(
            provider: 'pos',
            providerEventId: 'mixed-event',
            scopeReference: $site->id,
            externalReference: 'MIXED-SERVICE',
            eventType: 'service_paid',
            revenueMinor: 5000,
            currency: 'MYR',
            occurredAt: $at,
            engineTouchAt: $engineTouch,
            networkClickId: $click->id,
            engineAttributionId: $attribution->id,
        );
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->with($site->id, 'MIXED-SERVICE', 'service_paid')->times($engineWins ? 4 : 3)->andReturn($evidence);
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);
        $post = fn () => app(VerifiedServicePosting::class)->postVerifiedService($site->id, 'MIXED-SERVICE', 'service_paid');

        expect($post)->toThrow(MerchantEventIdentityConflict::class)
            ->and(AffiliateConversion::query()->count())->toBe(0);

        $approval = Mockery::mock(VerifiedServiceAuthorization::class);
        $approval->shouldReceive('approvalReference')->with(Mockery::type(VerifiedMerchantEvent::class), $engineWins ? 'engine' : 'network')->once()->andReturn('approved-mixed-service-policy');
        app()->instance(VerifiedServiceAuthorization::class, $approval);

        $response = reportConversion([
            'site' => $site->domain,
            'link_code' => $link->link->slug,
            'network_click_id' => $click->id,
            'external_reference' => 'MIXED-SERVICE',
            'event_type' => 'service_paid',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'network_clicked_at' => $networkTouch->toIso8601String(),
            'occurred_at' => $at->toIso8601String(),
            'commission_minor' => null,
            'commission_currency' => null,
            'commission_evidence_reference' => null,
        ], 'site-secret');

        expect($response->getStatusCode())->toBe(200)
            ->and(MerchantEventPosting::query()->sole()->route)->toBe($engineWins ? 'engine' : 'network');

        if ($engineWins) {
            expect(NetworkConversionLeg::query()->sole()->status)->toBe(LegStatus::Superseded)
                ->and(AffiliateConversion::query()->count())->toBe(0);
            $posted = $post();
            expect($posted->commissionMinor)->toBe(500)
                ->and($post()->id)->toBe($posted->id)
                ->and(AffiliateConversion::query()->sole()->origin)->toBe(VerifiedServicePosting::SOURCE);
        } else {
            expect(NetworkConversionLeg::query()->sole()->status)->toBe(LegStatus::Posted)
                ->and(fn () => $post())->toThrow(MerchantEventIdentityConflict::class)
                ->and(AffiliateConversion::query()->sole()->accepted_external_leg_id)->toBe(NetworkConversionLeg::query()->sole()->id);
        }

        expect(AffiliateConversion::query()->count())->toBe(1);
    });
})->with([true, false]);

test('external paid service requires independent network owned verification and preserves the evidence identity', function (): void {
    [$site, $offer, , $link] = postbackFixtures('external-service.example');
    $offer->update(['payout_operator' => PayoutOperator::HostManual]);
    $payload = [
        'site' => $site->domain,
        'link_code' => $link->link->slug,
        'external_reference' => 'EXTERNAL-SERVICE-1',
        'event_type' => 'service_paid',
        'revenue_minor' => 10000,
        'currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        'network_clicked_at' => CarbonImmutable::now()->subMinutes(2)->toIso8601String(),
    ];

    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->exists())->toBeFalse();

    $verifier = Mockery::mock(ExternalServiceEvidenceVerifier::class);
    $baseline = DB::transactionLevel();
    $verifier->shouldReceive('verify')->twice()->andReturnUsing(function (ExternalServiceSubject $subject) use ($baseline): VerifiedExternalServiceEvidence {
        expect(DB::transactionLevel())->toBe($baseline);

        return new VerifiedExternalServiceEvidence($subject, 'verified-pos', 'external-service-event', 'approved-service-terms', $subject->originalOccurredAt);
    });
    app()->instance(ExternalServiceEvidenceVerifier::class, $verifier);
    expect(DB::transaction(fn () => reportConversion($payload, 'site-secret'))->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->exists())->toBeFalse();
    expect(reportConversion($payload, 'site-secret')->getStatusCode())->toBe(200)
        ->and(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
        ->and(NetworkConversionLeg::query()->sole()->external_service_evidence_key)->toBeString()
        ->and(reportConversion(array_replace($payload, ['external_reference' => 'EXTERNAL-SERVICE-ALIAS']), 'site-secret')->getStatusCode())->toBe(409)
        ->and(NetworkConversionLeg::query()->count())->toBe(1)
        ->and(AffiliateConversion::query()->count())->toBe(0);

    $leg = NetworkConversionLeg::query()->sole();
    app()->forgetInstance(ExternalServiceEvidenceVerifier::class);
    $adjust = fn () => app(AdjustConversionLeg::class)->execute($leg->id, 'refund-1', -2000, 'Verified refund', newCommissionMinor: 1200, commissionEvidenceReference: 'refund-evidence');
    $reverse = fn () => app(ReverseConversionLeg::class)->execute($leg->id, 'Verified cancellation');
    expect($adjust)->toThrow(InvalidArgumentException::class)
        ->and($reverse)->toThrow(InvalidArgumentException::class)
        ->and(NetworkConversionLeg::query()->count())->toBe(1);

    $correctionVerifier = Mockery::mock(ExternalServiceEvidenceVerifier::class);
    $correctionVerifier->shouldReceive('verify')->twice()->andReturnUsing(function (ExternalServiceSubject $subject) use ($leg, $baseline): VerifiedExternalServiceEvidence {
        expect(DB::transactionLevel())->toBe($baseline)
            ->and($subject->originalEvidenceKey)->toBe($leg->external_service_evidence_key);

        return new VerifiedExternalServiceEvidence($subject, 'verified-pos', 'correction-' . $subject->operationReference, 'approved-correction-terms', CarbonImmutable::now());
    });
    app()->instance(ExternalServiceEvidenceVerifier::class, $correctionVerifier);
    expect(fn () => DB::transaction($adjust))->toThrow(InvalidArgumentException::class, 'transaction boundary')
        ->and(fn () => DB::transaction($reverse))->toThrow(InvalidArgumentException::class, 'transaction boundary');
    $adjustment = $adjust();
    expect($adjustment->revenue_minor)->toBe(-2000)
        ->and($adjustment->external_service_evidence_key)->toBeString()
        ->and($adjust()->id)->toBe($adjustment->id);
    $reversal = $reverse();
    expect($reversal->external_service_evidence_key)->toBeString()
        ->and($reverse()->id)->toBe($reversal->id)
        ->and($leg->fresh()->status)->toBe(LegStatus::Reversed)
        ->and(NetworkConversionLeg::query()->count())->toBe(3);
});

test('external service correction rejects proof when commercial terms change after verification', function (): void {
    [$site, $offer, , $link] = postbackFixtures('stale-external-service.example');
    $offer->update(['payout_operator' => PayoutOperator::HostManual]);
    $verifier = Mockery::mock(ExternalServiceEvidenceVerifier::class);
    $verifier->shouldReceive('verify')->once()->andReturnUsing(fn (ExternalServiceSubject $subject): VerifiedExternalServiceEvidence => new VerifiedExternalServiceEvidence($subject, 'verified-pos', 'stale-service-event', 'approved-service-terms', $subject->originalOccurredAt));
    app()->instance(ExternalServiceEvidenceVerifier::class, $verifier);

    expect(reportConversion([
        'site' => $site->domain,
        'link_code' => $link->link->slug,
        'external_reference' => 'STALE-EXTERNAL-SERVICE',
        'event_type' => 'service_paid',
        'revenue_minor' => 10000,
        'currency' => 'MYR',
        'occurred_at' => CarbonImmutable::now()->subMinute()->toIso8601String(),
        'network_clicked_at' => CarbonImmutable::now()->subMinutes(2)->toIso8601String(),
    ], 'site-secret')->getStatusCode())->toBe(200);

    $leg = NetworkConversionLeg::query()->sole();
    $correctionVerifier = Mockery::mock(ExternalServiceEvidenceVerifier::class);
    $correctionVerifier->shouldReceive('verify')->once()->andReturnUsing(function (ExternalServiceSubject $subject) use ($leg): VerifiedExternalServiceEvidence {
        DB::table($leg->getTable())->where('id', $leg->id)->update(['revenue_minor' => 11000]);

        return new VerifiedExternalServiceEvidence($subject, 'verified-pos', 'stale-correction', 'approved-correction-terms', CarbonImmutable::now());
    });
    app()->instance(ExternalServiceEvidenceVerifier::class, $correctionVerifier);

    expect(fn () => app(AdjustConversionLeg::class)->execute($leg->id, 'refund-stale', -2000, 'Verified refund', newCommissionMinor: 1200, commissionEvidenceReference: 'refund-evidence'))
        ->toThrow(InvalidArgumentException::class, 'no longer matches')
        ->and(NetworkConversionLeg::query()->count())->toBe(1)
        ->and($leg->fresh()->status)->toBe(LegStatus::Posted);
});

describe('merchant ingestion recovery and isolation', function (): void {
    test('padded references replay as the same commercial event and whitespace event types use the default', function (): void {
        [, , , $link] = postbackFixtures('padded-reference.example');
        $occurredAt = CarbonImmutable::now()->subMinute();

        $payload = [
            'site' => 'padded-reference.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-PADDED',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'commission_minor' => 750,
            'commission_currency' => 'MYR',
            'commission_evidence_reference' => 'EVID-PADDED',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ];

        expect(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(reportConversion(array_merge($payload, ['external_reference' => ' ORDER-PADDED ', 'event_type' => '   ']), 'site-secret')->getData(true)['duplicate'])->toBeTrue()
            ->and(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(NetworkConversionLeg::query()->sole()->external_reference)->toBe('ORDER-PADDED');
    });

    test('replay with a different sub-id conflicts instead of returning the original leg', function (): void {
        [, , , $link] = postbackFixtures('sub-id-replay.example');
        $occurredAt = CarbonImmutable::now()->subMinute();

        $payload = [
            'site' => 'sub-id-replay.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-SUBID',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'sub_id' => 'blog',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ];

        expect(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(reportConversion(array_merge($payload, ['sub_id' => 'other']), 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);
    });

    test('a concurrent locked replay compares recorded sub-ids instead of treating replay sub-ids as absent', function (): void {
        [$site, $offer, $affiliate] = postbackFixtures('locked-replay-sub.example');
        $occurredAt = CarbonImmutable::now()->startOfSecond();
        $table = (new NetworkConversionLeg)->getTable();
        $inserted = false;
        $insertedId = null;

        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use (&$inserted, &$insertedId, $affiliate, $offer, $occurredAt, $site, $table): void {
            if ($inserted || $event->connection->transactionLevel() !== 0 || ! str_starts_with($event->sql, 'select') || ! str_contains($event->sql, $table) || ! str_contains($event->sql, 'idempotency_key')) {
                return;
            }

            $inserted = true;
            $insertedId = (string) NetworkConversionLeg::factory()->forOffer($offer)->create([
                'affiliate_id' => (string) $affiliate->getKey(),
                'site_id' => $site->id,
                'external_reference' => 'ORDER-LOCKED-REPLAY',
                'event_type' => 'purchase',
                'idempotency_key' => CommercialEventIdentity::key((string) $site->id, 'ORDER-LOCKED-REPLAY', 'purchase'),
                'status' => LegStatus::Posted,
                'revenue_minor' => 5000,
                'revenue_currency' => 'MYR',
                'occurred_at' => $occurredAt,
                'sub_id' => 'blog',
                'sub_id_2' => 'two',
                'sub_id_3' => 'three',
            ])->getKey();
        });

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'ORDER-LOCKED-REPLAY',
            occurredAt: $occurredAt,
            subId: 'blog',
            subId2: 'two',
            subId3: 'three',
        );

        expect($inserted)->toBeTrue()
            ->and((string) $leg->getKey())->toBe($insertedId)
            ->and(NetworkConversionLeg::query()->count())->toBe(1);
    });

    test('the same external reference on different sites records distinct legs', function (): void {
        [, , , $linkA] = postbackFixtures('cross-site-a.example');
        [$siteB, , , $linkB] = postbackFixtures('cross-site-b.example');
        $occurredAt = CarbonImmutable::now()->subMinute();

        $base = [
            'external_reference' => 'ORDER-CROSS-SITE',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ];

        expect(reportConversion(array_merge($base, ['site' => 'cross-site-a.example', 'link_code' => $linkA->link->slug]), 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(reportConversion(array_merge($base, ['site' => 'cross-site-b.example', 'link_code' => $linkB->link->slug]), 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(NetworkConversionLeg::query()->count())->toBe(2)
            ->and(NetworkConversionLeg::query()->where('site_id', $siteB->id)->sole()->external_reference)->toBe('ORDER-CROSS-SITE');
    });

    test('replay through a different creator link conflicts', function (): void {
        [$site, $offer, , $link] = postbackFixtures('link-variation.example');
        $otherAffiliate = Affiliate::create([
            'code' => 'OTH' . uniqid(),
            'handle' => 'other-' . uniqid(),
            'name' => 'Other Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]);
        $otherLink = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $otherAffiliate->getKey())->create(['currency' => 'MYR']);
        $occurredAt = CarbonImmutable::now()->subMinute();

        $payload = [
            'site' => 'link-variation.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-LINK-VARIANT',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ];

        expect(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(reportConversion(array_merge($payload, ['link_code' => $otherLink->link->slug]), 'site-secret')->getStatusCode())->toBe(409)
            ->and(NetworkConversionLeg::query()->count())->toBe(1)
            ->and($site->id)->not->toBeNull();
    });

    test('a duplicate report re-enqueues creator postbacks when the recorded event was lost', function (): void {
        Queue::fake();
        [, $offer, $affiliate, $link] = postbackFixtures('redrive.example');
        $offer->update(['requires_approval' => false]);

        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $occurredAt = CarbonImmutable::now()->subMinute();
        $payload = [
            'site' => 'redrive.example',
            'link_code' => $link->link->slug,
            'external_reference' => 'ORDER-REDRIVE',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ];

        Event::fake([NetworkConversionRecorded::class]);

        expect(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeFalse()
            ->and(CreatorPostbackDelivery::query()->count())->toBe(0);

        expect(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
            ->and(reportConversion($payload, 'site-secret')->getData(true)['duplicate'])->toBeTrue()
            ->and(CreatorPostbackDelivery::query()->count())->toBe(1);

        Queue::assertPushed(DeliverCreatorPostbackJob::class);
    });

    test('a coupon-only void reaches a link and coupon leg', function (): void {
        [, $offer, $affiliate, $link] = postbackFixtures('coupon-void.example');
        $offer->update(['requires_approval' => false]);
        $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'LINK-COUPON-1');
        $occurredAt = CarbonImmutable::now()->subMinute();

        $reported = reportConversion([
            'site' => 'coupon-void.example',
            'link_code' => $link->link->slug,
            'coupon_code' => $coupon->code,
            'external_reference' => 'ORDER-LINK-COUPON',
            'event_type' => 'purchase',
            'revenue_minor' => 5000,
            'currency' => 'MYR',
            'occurred_at' => $occurredAt->toIso8601String(),
            'network_clicked_at' => $occurredAt->subMinute()->toIso8601String(),
        ], 'site-secret');

        expect($reported->getStatusCode())->toBe(200);

        $leg = NetworkConversionLeg::query()->sole();

        $voidRequest = Request::create('/api/affiliate-network/conversions/void', 'POST', [
            'site' => 'coupon-void.example',
            'coupon_code' => $coupon->code,
            'external_reference' => 'ORDER-LINK-COUPON',
            'event_type' => 'purchase',
            'reason' => 'refund',
        ], [], [], ['HTTP_AUTHORIZATION' => 'Bearer site-secret']);

        $voided = app()->call(VoidNetworkConversionController::class, ['request' => $voidRequest]);

        expect($voided->getStatusCode())->toBe(200)
            ->and($leg->fresh()->status)->toBe(LegStatus::Reversed);
    });

    test('direct posting rejects references beyond the storage bound', function (): void {
        [, $offer, $affiliate] = postbackFixtures('direct-length.example');
        $reference = str_repeat('A', 121);

        expect(fn () => app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: $reference,
            externalCommission: externalNetworkCommission((string) $offer->getKey(), $reference, 750, 'MYR'),
        ))->toThrow(InvalidArgumentException::class)
            ->and(NetworkConversionLeg::query()->count())->toBe(0);
    });
});
