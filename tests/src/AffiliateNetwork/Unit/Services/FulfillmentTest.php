<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkPostedConversion;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliateLedgerFulfillmentDriver;
use AIArmada\AffiliateNetwork\Drivers\HostManualFulfillmentDriver;
use AIArmada\AffiliateNetwork\Drivers\PayoutFulfillmentRouter;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliateProfileRequired;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use Illuminate\Support\Str;

function fulfillmentLink(string $affiliateId, array $offerAttributes = []): AffiliateOfferLink
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'ful-' . uniqid() . '.example']);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'landing_url' => 'https://ful.example/landing',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
    ], $offerAttributes));

    return AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId($affiliateId)->create();
}

function makeAffiliate(string $code = 'FUL'): Affiliate
{
    return Affiliate::create([
        'code' => $code . uniqid(),
        'name' => 'Fulfillment Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
}

describe('fulfillment', function (): void {
    test('host fulfillment records runs idempotently', function (): void {
        $affiliateId = (string) makeAffiliate('FULHOST')->getKey();
        $link = fulfillmentLink($affiliateId, ['payout_operator' => PayoutOperator::HostManual]);
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: $affiliateId,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-1',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-1', 1000, 'MYR'),
        );

        $first = app(FulfillConversionLeg::class)->execute((string) $leg->getKey(), 'RUN-42');
        $second = app(FulfillConversionLeg::class)->execute((string) $leg->getKey(), 'RUN-99');

        expect($first->metadata['fulfilled']['adapter'])->toBe('host-manual')
            ->and($first->metadata['fulfilled']['reference'])->toBe('RUN-42')
            ->and($second->metadata['fulfilled'])->toBe($first->metadata['fulfilled'])
            ->and($second->fulfilled_at)->not->toBeNull();
    });

    test('standalone recording leaves a posted leg unfulfilled until the host records a run', function (): void {
        app()->instance(AffiliateIdentityResolver::class, new UserKeyIdentityDriver);
        $affiliateId = (string) User::factory()->create()->getKey();
        $link = fulfillmentLink($affiliateId, ['payout_operator' => PayoutOperator::HostManual]);

        $leg = app(RecordNetworkConversion::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: $affiliateId,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-HOST-1',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-HOST-1', 1000, 'MYR'),
        );

        expect(app(Fulfillment::class)->fulfillsAutomatically($leg->payout_operator))->toBeFalse()
            ->and($leg->metadata['fulfilled'] ?? null)->toBeNull();

        $fulfilled = app(FulfillConversionLeg::class)->execute((string) $leg->getKey(), 'HOST-PAYOUT-1');

        expect($fulfilled->metadata['fulfilled']['reference'])->toBe('HOST-PAYOUT-1');
    });

    test('host fulfillment requires a posted leg and a non-empty reference', function (): void {
        $host = new HostManualFulfillmentDriver;
        $affiliateId = (string) makeAffiliate('FULGUARD')->getKey();
        $link = fulfillmentLink($affiliateId, ['payout_operator' => PayoutOperator::HostManual]);

        $posted = app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: $affiliateId,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-HOST-GUARD',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-HOST-GUARD', 1000, 'MYR'),
        );

        expect(fn () => $host->fulfill($posted->toSnapshot()))->toThrow(InvalidArgumentException::class);

        $provisional = app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: $affiliateId,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-HOST-PROVISIONAL',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-HOST-PROVISIONAL', 1000, 'MYR'),
            status: LegStatus::Provisional,
        );

        expect(fn () => $host->fulfill($provisional->toSnapshot(), 'HOST-PAYOUT-2'))->toThrow(RuntimeException::class);
    });

    test('caller metadata cannot manufacture a completed fulfillment receipt', function (): void {
        $affiliate = makeAffiliate('FORGED');
        $link = fulfillmentLink((string) $affiliate->getKey());
        $forged = [
            'adapter' => 'affiliate-ledger',
            'reference' => 'invented-payment',
            'fulfilled_at' => now()->toIso8601String(),
        ];
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-FORGED',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-FORGED', 1000, 'MYR'),
            metadata: ['fulfilled' => $forged, 'reconciliation_required' => true],
        );

        expect($leg->metadata['fulfilled'] ?? null)->toBeNull()
            ->and($leg->metadata['reconciliation_required'] ?? null)->toBeNull()
            ->and($leg->fulfilled_at)->toBeNull();

        $leg->forceFill(['metadata' => ['fulfilled' => $forged]])->save();

        $result = app(Fulfillment::class)->fulfill($leg->toSnapshot());

        expect($result->receipt?->reference)->not->toBe('invented-payment')
            ->and(AffiliateConversion::query()->where('external_reference', 'FUL-FORGED')->count())->toBe(1);
        expect(fn () => (new HostManualFulfillmentDriver)->fulfill($leg->toSnapshot()))
            ->toThrow(InvalidArgumentException::class);
    });

    test('engine fulfillment posts the payout share to merchant books', function (): void {
        $affiliate = makeAffiliate();
        $link = fulfillmentLink((string) $affiliate->getKey(), ['network_fee_bp' => 2000]);

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-2',
            externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-2', 1000, 'MYR'),
        );

        $result = app(Fulfillment::class)->fulfill($leg->toSnapshot());

        $conversion = AffiliateConversion::query()
            ->where('origin', 'marketplace')
            ->where('external_reference', 'FUL-2')
            ->firstOrFail();

        expect($result->receipt?->adapter)->toBe('affiliate-ledger')
            ->and($conversion->commission_minor)->toBe(800)
            ->and($conversion->metadata['gross_commission_minor'])->toBe(1000)
            ->and($conversion->metadata['network_fee_minor'])->toBe(200);
    });

    test('integrated posting rejects an unknown affiliate before creating a financial obligation', function (): void {
        $ghostId = (string) Str::uuid();
        $link = fulfillmentLink($ghostId);

        expect(fn () => app(PostConversionLeg::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: $ghostId,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FUL-3',
        ))->toThrow(AffiliateProfileRequired::class)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->exists())->toBeFalse();
    });

    test('engine fulfillment rejects missing, rejected, and altered merchant postings', function (): void {
        $link = fulfillmentLink('ful-invalid-' . uniqid());
        $responses = [
            ['response' => null, 'reason' => 'merchant_not_found'],
            ['response' => new NetworkPostedConversion('posted-1', 'FUL', 800, 'MYR', 'rejected'), 'reason' => 'merchant_rejected'],
            ['response' => new NetworkPostedConversion('posted-2', 'FUL', 799, 'MYR', 'pending'), 'reason' => 'commission_mismatch'],
            ['response' => new NetworkPostedConversion('posted-3', 'FUL', 800, 'USD', 'pending'), 'reason' => 'currency_mismatch'],
        ];

        foreach ($responses as $index => $case) {
            $leg = NetworkConversionLeg::factory()->create([
                'offer_id' => $link->offer_id,
                'site_id' => $link->site_id,
                'affiliate_id' => 'ful-invalid-' . $index,
                'status' => LegStatus::Posted,
                'payout_minor' => 800,
                'commission_currency' => 'MYR',
                'external_reference' => 'FUL-INVALID-' . $index,
            ]);

            $ledger = mock(NetworkLedger::class);
            $ledger->shouldReceive('post')->once()->andReturn($case['response']);

            app()->instance(Fulfillment::class, new AffiliateLedgerFulfillmentDriver($ledger));

            $leg = app(FulfillConversionLeg::class)->execute((string) $leg->getKey());
            $metadata = $leg->metadata;

            expect($metadata['unfulfillable'])->toBe($case['reason'])
                ->and($metadata['fulfilled'] ?? null)->toBeNull()
                ->and($leg->fulfilled_at)->toBeNull();
        }
    });

    test('only posted legs fulfill through the engine', function (): void {
        $link = fulfillmentLink('ful-aff-4');
        $leg = NetworkConversionLeg::factory()->create([
            'offer_id' => $link->offer_id,
            'affiliate_id' => 'ful-aff-4',
            'status' => LegStatus::Provisional,
        ]);

        app(FulfillConversionLeg::class)->execute((string) $leg->getKey());
    })->throws(RuntimeException::class);

    test('mixed payout operators remain immutable after an offer changes', function (): void {
        $affiliate = makeAffiliate('MIXED');
        $manual = fulfillmentLink((string) $affiliate->getKey(), ['payout_operator' => PayoutOperator::HostManual]);
        $automatic = fulfillmentLink((string) $affiliate->getKey(), ['payout_operator' => PayoutOperator::AffiliateLedger]);

        $record = static fn (AffiliateOfferLink $link, string $reference): NetworkConversionLeg => app(RecordNetworkConversion::class)->execute(
            offerId: (string) $link->offer_id,
            affiliateId: (string) $link->affiliate_id,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: $reference,
            externalCommission: externalNetworkCommission((string) $link->offer_id, $reference, 1000, 'MYR'),
        );

        $manualLeg = $record($manual, 'MIXED-MANUAL');
        $automaticLeg = $record($automatic, 'MIXED-AUTO');

        expect($manualLeg->payout_operator)->toBe(PayoutOperator::HostManual)
            ->and($manualLeg->fulfilled_at)->toBeNull()
            ->and($automaticLeg->payout_operator)->toBe(PayoutOperator::AffiliateLedger)
            ->and($automaticLeg->fulfilled_at)->not->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'MIXED-MANUAL')->exists())->toBeFalse()
            ->and(AffiliateConversion::query()->where('external_reference', 'MIXED-AUTO')->count())->toBe(1);

        AffiliateOffer::query()->whereKey($manual->offer_id)->update(['payout_operator' => PayoutOperator::AffiliateLedger]);
        $fulfilled = app(FulfillConversionLeg::class)->execute((string) $manualLeg->getKey(), 'MANUAL-EVIDENCE');

        expect($fulfilled->metadata['fulfilled']['adapter'])->toBe('host-manual')
            ->and(AffiliateConversion::query()->where('external_reference', 'MIXED-MANUAL')->exists())->toBeFalse();
        expect(fn () => $fulfilled->update(['payout_operator' => PayoutOperator::AffiliateLedger]))
            ->toThrow(LogicException::class);
    });

    test('the selected ledger operator cannot fall back to host manual', function (): void {
        $router = new PayoutFulfillmentRouter(new HostManualFulfillmentDriver);

        expect($router->fulfillsAutomatically(PayoutOperator::HostManual))->toBeFalse();
        expect(fn () => $router->fulfillsAutomatically(PayoutOperator::AffiliateLedger))
            ->toThrow(AffiliatesNotInstalled::class);
    });

    test('suite binds the explicit payout router', function (): void {
        expect(app(Fulfillment::class))->toBeInstanceOf(PayoutFulfillmentRouter::class)
            ->and(app(Fulfillment::class)->fulfillsAutomatically(PayoutOperator::AffiliateLedger))->toBeTrue()
            ->and(app(Fulfillment::class)->fulfillsAutomatically(PayoutOperator::HostManual))->toBeFalse();
    });
});

test('does not acknowledge fulfillment when its receipt cannot be persisted', function (): void {
    $affiliateId = (string) makeAffiliate('VETO')->getKey();
    $link = fulfillmentLink($affiliateId, ['payout_operator' => PayoutOperator::HostManual]);
    $leg = app(PostConversionLeg::class)->execute(
        offerId: (string) $link->offer_id,
        affiliateId: $affiliateId,
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'FUL-VETO',
        externalCommission: externalNetworkCommission((string) $link->offer_id, 'FUL-VETO', 1000, 'MYR'),
    );
    NetworkConversionLeg::saving(static fn (): bool => false);

    expect(fn () => app(FulfillConversionLeg::class)->execute((string) $leg->getKey(), 'VETO'))
        ->toThrow(RuntimeException::class, 'Conversion leg fulfillment receipt persistence was cancelled.')
        ->and($leg->fresh()->fulfilled_at)->toBeNull();
});
