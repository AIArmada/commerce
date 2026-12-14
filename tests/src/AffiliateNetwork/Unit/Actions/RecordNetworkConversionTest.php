<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

describe('RecordNetworkConversion', function (): void {
    beforeEach(function (): void {
        $this->action = app(RecordNetworkConversion::class);
        $this->site = AffiliateSite::factory()->verified()->create();
        $this->offer = AffiliateOffer::factory()->published()->forSite($this->site)->create();
        $this->affiliate = Affiliate::create([
            'code' => 'AFF' . uniqid(),
            'name' => 'Test Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);
        $this->link = AffiliateOfferLink::factory()
            ->forOffer($this->offer)
            ->forAffiliateId((string) $this->affiliate->getKey())
            ->withStats(0, 5, 10000)
            ->create();
    });

    test('increments conversion and revenue', function (): void {
        $this->action->execute(
            offerId: (string) $this->offer->id,
            affiliateId: (string) $this->affiliate->getKey(),
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'REC-CONV-1',
            externalCommission: externalNetworkCommission((string) $this->offer->id, 'REC-CONV-1', 500, 'MYR'),
            linkId: (string) $this->link->id,
        );

        $fresh = $this->link->fresh();
        expect($fresh->conversions)->toBe(6);
        expect($fresh->revenue)->toBe(15000);
    });

    test('records conversion without revenue', function (): void {
        $link = AffiliateOfferLink::factory()
            ->forOffer($this->offer)
            ->forAffiliateId((string) $this->affiliate->getKey())
            ->create();

        $this->action->execute(
            offerId: (string) $this->offer->id,
            affiliateId: (string) $this->affiliate->getKey(),
            revenueMinor: 0,
            currency: 'MYR',
            externalReference: 'REC-CONV-2',
            externalCommission: externalNetworkCommission((string) $this->offer->id, 'REC-CONV-2', 0, 'MYR'),
            linkId: (string) $link->id,
        );

        $fresh = $link->fresh();
        expect($fresh->conversions)->toBe(1);
        expect($fresh->revenue)->toBe(0);
    });

    test('dispatches NetworkConversionRecorded event', function (): void {
        Event::fake([NetworkConversionRecorded::class]);

        $this->action->execute(
            offerId: (string) $this->offer->id,
            affiliateId: (string) $this->affiliate->getKey(),
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'REC-CONV-3',
            externalCommission: externalNetworkCommission((string) $this->offer->id, 'REC-CONV-3', 500, 'MYR'),
            linkId: (string) $this->link->id,
        );

        Event::assertDispatched(
            NetworkConversionRecorded::class,
            fn (NetworkConversionRecorded $event): bool => $event->leg->linkId === (string) $this->link->id
                && $event->counterRevenueMinor === 5000,
        );
    });

    test('rolls back acceptance, funding and counters when automatic fulfillment throws', function (): void {
        $this->site->update(['prepaid_balance_minor' => 1000, 'budget_currency' => 'MYR']);
        Event::fake([NetworkConversionRecorded::class]);
        $fulfillment = Mockery::mock(Fulfillment::class);
        $fulfillment->shouldReceive('fulfillsAutomatically')->twice()->with(PayoutOperator::AffiliateLedger)->andReturnTrue();
        $fulfillment->shouldReceive('fulfill')->once()->andThrow(RuntimeException::class, 'Fulfillment interrupted');
        $fulfillment->shouldReceive('fulfill')->once()->andReturnUsing(fn (NetworkLegSnapshot $leg): FulfillmentResult => new FulfillmentResult(
            receipt: new FulfillmentReceipt($leg->id, $leg->payoutOperator->value, 'accepted-reference', CarbonImmutable::now()),
        ));
        app()->instance(Fulfillment::class, $fulfillment);
        $this->offer->update(['payout_operator' => PayoutOperator::AffiliateLedger]);
        $action = app(RecordNetworkConversion::class);
        $record = fn (): NetworkConversionLeg => $action->execute(
            offerId: (string) $this->offer->id,
            affiliateId: (string) $this->affiliate->getKey(),
            revenueMinor: 5000,
            currency: 'MYR',
            externalReference: 'REC-CONV-ATOMIC',
            externalCommission: externalNetworkCommission((string) $this->offer->id, 'REC-CONV-ATOMIC', 500, 'MYR'),
            linkId: (string) $this->link->id,
        );

        expect($record)->toThrow(RuntimeException::class, 'Fulfillment interrupted')
            ->and(NetworkConversionLeg::query()->count())->toBe(0)
            ->and($this->site->fresh()->prepaid_balance_minor)->toBe(1000)
            ->and($this->link->fresh()->conversions)->toBe(5)
            ->and($this->link->fresh()->revenue)->toBe(10000);
        Event::assertNotDispatched(NetworkConversionRecorded::class);

        $leg = $record();
        $retry = $record();

        expect($retry->id)->toBe($leg->id)
            ->and($leg->fulfilled_at)->not->toBeNull()
            ->and($this->site->fresh()->prepaid_balance_minor)->toBe(500)
            ->and($this->link->fresh()->conversions)->toBe(6)
            ->and($this->link->fresh()->revenue)->toBe(15000);
        Event::assertDispatchedTimes(NetworkConversionRecorded::class, 1);
    });
});
