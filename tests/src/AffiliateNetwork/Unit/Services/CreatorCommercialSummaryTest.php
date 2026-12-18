<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\CreatorPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\VerifiedCreatorPayment;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIdentityDriver;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordCreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

describe('CreatorCommercialSummaryQuery', function (): void {
    test('commercial outcomes sum unfulfilled legs per currency', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1000,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 2000,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-1',
            'status' => LegStatus::Posted,
            'commission_currency' => 'USD',
            'payout_minor' => 5000,
        ]);

        $balances = app(CreatorCommercialSummaryQuery::class)->for('bal-aff-1');

        expect($balances)->toHaveKey('MYR')
            ->and($balances['MYR']->unfulfilledMinor)->toBe(3000)
            ->and($balances)->toHaveKey('USD')
            ->and($balances['USD']->unfulfilledMinor)->toBe(5000)
            ->and(app(CreatorCommercialSummaryQuery::class)->for('bal-nobody'))->toBe([]);
    });

    test('commercial outcomes span chunk boundaries without dropping or duplicating roots', function (): void {
        $site = AffiliateSite::factory()->verified()->create();
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();

        NetworkConversionLeg::factory()->count(501)->forOffer($offer)->create([
            'affiliate_id' => 'chunk-aff',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 10,
        ]);

        $query = app(CreatorCommercialSummaryQuery::class);
        $summary = $query->for('chunk-aff')['MYR'];
        $statement = $query->statementForPeriod('chunk-aff', 'MYR', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

        expect($summary->unfulfilledMinor)->toBe(5010)
            ->and($summary->outstandingMinor)->toBe(5010)
            ->and($query->obligations('chunk-aff', 'MYR'))->toHaveCount(501)
            ->and($statement->earnedMinor)->toBe(5010)
            ->and($statement->closingOutstandingMinor)->toBe(5010)
            ->and($statement->obligations)->toHaveCount(501);
    });

    test('chunked commercial outcomes are not shifted by roots inserted behind the cursor', function (): void {
        $site = AffiliateSite::factory()->verified()->create();
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();

        NetworkConversionLeg::factory()->count(501)->forOffer($offer)->create([
            'affiliate_id' => 'chunk-race',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 10,
            'occurred_at' => CarbonImmutable::now(),
        ]);

        $table = (new NetworkConversionLeg)->getTable();
        $inserted = false;

        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use (&$inserted, $offer, $table): void {
            if ($inserted || ! str_starts_with($event->sql, 'select') || ! str_contains($event->sql, $table) || ! str_contains($event->sql, 'occurred_at')) {
                return;
            }

            $inserted = true;

            NetworkConversionLeg::factory()->forOffer($offer)->create([
                'affiliate_id' => 'chunk-race',
                'status' => LegStatus::Posted,
                'commission_currency' => 'MYR',
                'payout_minor' => 10,
                'occurred_at' => CarbonImmutable::now()->subHour(),
            ]);
        });

        $obligations = app(CreatorCommercialSummaryQuery::class)->obligations('chunk-race', 'MYR');

        expect($inserted)->toBeTrue()
            ->and($obligations)->toHaveCount(501)
            ->and(collect($obligations)->pluck('legId')->unique())->toHaveCount(501);
    });

    test('provisional and superseded legs do not contribute to outstanding outcomes', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Pending,
            'commission_currency' => 'MYR',
            'payout_minor' => 700,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Provisional,
            'commission_currency' => 'MYR',
            'payout_minor' => 900,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Superseded,
            'commission_currency' => 'MYR',
            'payout_minor' => 900,
        ]);
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'bal-aff-2',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1000,
        ]);

        $balance = app(CreatorCommercialSummaryQuery::class)->for('bal-aff-2')['MYR'];

        expect($balance->pendingMinor)->toBe(700)
            ->and($balance->unfulfilledMinor)->toBe(1000)
            ->and($balance->recordedFulfillmentMinor)->toBe(0)
            ->and($balance->reversedMinor)->toBe(0);
    });
    test('recorded fulfillment is not a creator payout balance', function (): void {
        NetworkConversionLeg::factory()->create([
            'affiliate_id' => 'commercial-handoff',
            'status' => LegStatus::Posted,
            'commission_currency' => 'MYR',
            'payout_minor' => 1200,
            'fulfilled_at' => now(),
        ]);

        $summary = app(CreatorCommercialSummaryQuery::class)->for('commercial-handoff')['MYR'];

        expect($summary->recordedFulfillmentMinor)->toBe(1200)
            ->and($summary->unfulfilledMinor)->toBe(0);
    });
});

test('verified host creator cash is separate from handoff and bounded by the obligation', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => false]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'payout_operator' => PayoutOperator::HostManual,
        'payout_minor' => 1000,
    ]);
    $other = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'payout_operator' => PayoutOperator::HostManual,
        'payout_minor' => 1000,
    ]);
    $integrated = NetworkConversionLeg::factory()->forOffer($offer)->create(['payout_operator' => PayoutOperator::AffiliateLedger]);

    expect(fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'FIRST'))
        ->toThrow(InvalidArgumentException::class, 'Independent creator payment')
        ->and(fn () => app(RecordCreatorPayment::class)->execute($integrated->id, 'FIRST'))->toThrow(InvalidArgumentException::class, 'host-manual');

    $baseline = DB::transactionLevel();
    app()->instance(CreatorPaymentVerifier::class, new class($baseline) implements CreatorPaymentVerifier
    {
        public function __construct(private readonly int $baseline) {}

        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            expect(DB::transactionLevel())->toBe($this->baseline);

            return new VerifiedCreatorPayment(
                $leg->id,
                (string) $leg->siteId,
                $reference === 'WRONG-RECIPIENT' ? 'other' : $leg->affiliateId,
                $reference === 'WRONG-PAYER' ? 'other-payer' : 'authorized-payer',
                'provider',
                $reference,
                $reference,
                $reference === 'SECOND' ? 600 : 400,
                $leg->commissionCurrency,
                CarbonImmutable::now(),
            );
        }
    });

    $action = app(RecordCreatorPayment::class);
    $first = $action->execute($leg->id, 'FIRST');

    expect($first->amount_minor)->toBe(400)
        ->and($action->execute($leg->id, 'FIRST')->id)->toBe($first->id)
        ->and($leg->fresh()->fulfilled_at)->toBeNull()
        ->and(fn () => $action->execute($other->id, 'FIRST'))->toThrow(InvalidArgumentException::class, 'already allocated')
        ->and(fn () => $action->execute($leg->id, 'WRONG-RECIPIENT'))->toThrow(InvalidArgumentException::class, 'Independent creator payment')
        ->and(fn () => $action->execute($leg->id, 'WRONG-PAYER'))->toThrow(InvalidArgumentException::class, 'same verified payer');

    $action->execute($leg->id, 'SECOND');

    expect(fn () => $action->execute($leg->id, 'EXCESS'))->toThrow(InvalidArgumentException::class, 'exceeds')
        ->and(CreatorPayment::query()->count())->toBe(2)
        ->and(fn () => $first->forceFill(['amount_minor' => 1])->save())->toThrow(LogicException::class, 'immutable')
        ->and(app(CreatorCommercialSummaryQuery::class)->for($leg->affiliate_id)[$leg->commission_currency]->verifiedHostPaidMinor)->toBe(1000);

    $leg->update(['status' => LegStatus::Reversed]);

    expect($action->execute($leg->id, 'FIRST')->id)->toBe($first->id)
        ->and(fn () => $action->execute($leg->id, 'LATE'))->toThrow(InvalidArgumentException::class, 'posted obligation')
        ->and(app(CreatorCommercialSummaryQuery::class)->for($leg->affiliate_id)[$leg->commission_currency]->verifiedHostPaidMinor)->toBe(1000);
});

test('host creator payment cannot bypass merchant cash settlement or a cancelled receipt write', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => true]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'payout_operator' => PayoutOperator::HostManual,
        'payout_minor' => 1000,
    ]);

    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, 1000, $leg->commissionCurrency, CarbonImmutable::now());
        }
    });

    $action = app(RecordCreatorPayment::class);
    expect(fn () => $action->execute($leg->id, 'CASH'))->toThrow(InvalidArgumentException::class, 'verified merchant cash settlement');

    $site->update(['require_settled_for_payout' => false]);
    $veto = true;
    CreatorPayment::creating(static function () use (&$veto): bool {
        return ! $veto;
    });

    expect(fn () => $action->execute($leg->id, 'CASH'))->toThrow(LogicException::class, 'cancelled')
        ->and(CreatorPayment::query()->count())->toBe(0);

    $veto = false;
    expect($action->execute($leg->id, 'CASH')->amount_minor)->toBe(1000);
});

test('creator payment reconciliation never exposes another owner payment as unmatched', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    app()->bind(AffiliateIdentityResolver::class, UserKeyIdentityDriver::class);
    $first = User::factory()->create();
    $second = User::factory()->create();
    $creator = 'shared-creator-reconciliation';
    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, 500, $leg->commissionCurrency, CarbonImmutable::now());
        }
    });

    foreach ([$first, $second] as $owner) {
        OwnerContext::withOwner($owner, function () use ($creator, $owner): void {
            $site = AffiliateSite::factory()->verified()->forOwner($owner)->create(['require_settled_for_payout' => false]);
            $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
            $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
                'affiliate_id' => $creator,
                'payout_operator' => PayoutOperator::HostManual,
                'status' => LegStatus::Posted,
                'commission_currency' => 'MYR',
                'payout_minor' => 1000,
            ]);
            app(RecordCreatorPayment::class)->execute($leg->id, 'payment-' . $owner->getKey());
        });
    }

    foreach ([$first, $second] as $owner) {
        OwnerContext::withOwner($owner, function () use ($creator): void {
            $summary = app(CreatorCommercialSummaryQuery::class)->for($creator)['MYR'];

            expect($summary->verifiedHostPaidMinor)->toBe(500)
                ->and($summary->unmatchedPaymentMinor)->toBe(0)
                ->and($summary->duplicatePaymentCount)->toBe(0);
        });
    }
});

test('creator reconciliation includes verified receipts owned by a different merchant', function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);
    app()->bind(AffiliateIdentityResolver::class, AffiliatesIdentityDriver::class);
    $merchant = User::factory()->create();
    $creator = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'CREATOR-RECONCILE',
        'name' => 'Creator Reconciliation',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $creator->getMorphClass(),
        'owner_id' => (string) $creator->getKey(),
    ]));
    $offer = OwnerContext::withOwner($merchant, function () use ($merchant): AffiliateOffer {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['require_settled_for_payout' => false]);

        return AffiliateOffer::factory()->published()->forSite($site)->create();
    });
    $leg = OwnerContext::withOwner($creator, fn (): NetworkConversionLeg => NetworkConversionLeg::factory()->forOffer($offer)->create([
        'affiliate_id' => $affiliate->id,
        'payout_operator' => PayoutOperator::HostManual,
        'status' => LegStatus::Posted,
        'commission_currency' => 'MYR',
        'payout_minor' => 1000,
    ]));
    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, 500, $leg->commissionCurrency, CarbonImmutable::now());
        }
    });
    OwnerContext::withOwner($merchant, fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'CREATOR-CASH'));

    OwnerContext::withOwner($creator, function () use ($affiliate): void {
        expect(CreatorPayment::query()->count())->toBe(0);
        $query = app(CreatorCommercialSummaryQuery::class);
        $summary = $query->for($affiliate->id)['MYR'];
        $statement = $query->statementForPeriod($affiliate->id, 'MYR', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

        expect($summary->verifiedHostPaidMinor)->toBe(500)
            ->and($summary->verifiedPaidMinor)->toBe(500)
            ->and($summary->outstandingMinor)->toBe(500)
            ->and($summary->unmatchedPaymentMinor)->toBe(0)
            ->and($statement->verifiedPaidInPeriodMinor)->toBe(500);
    });

    OwnerContext::withOwner(User::factory()->create(), fn () => expect(app(CreatorCommercialSummaryQuery::class)->for($affiliate->id))->toBe([]));
});

test('creator payment by another owner or explicit global context never reaches the verifier', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $merchant = User::factory()->create();
    $other = User::factory()->create();
    [$site, $leg] = OwnerContext::withOwner($merchant, function () use ($merchant): array {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['require_settled_for_payout' => false]);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
        $affiliate = Affiliate::forceCreate([
            'code' => 'FOREIGN-' . uniqid(),
            'handle' => 'foreign-' . uniqid(),
            'name' => 'Foreign Owner Affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'owner_type' => $merchant->getMorphClass(),
            'owner_id' => (string) $merchant->getKey(),
        ]);

        return [$site, NetworkConversionLeg::factory()->forOffer($offer)->create([
            'site_id' => $site->id,
            'affiliate_id' => (string) $affiliate->getKey(),
            'payout_operator' => PayoutOperator::HostManual,
            'status' => LegStatus::Posted,
            'payout_minor' => 1000,
        ])];
    });
    $verifier = new class implements CreatorPaymentVerifier
    {
        public int $calls = 0;

        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            $this->calls++;

            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, 400, $leg->commissionCurrency, CarbonImmutable::now());
        }
    };
    app()->instance(CreatorPaymentVerifier::class, $verifier);

    expect(fn () => OwnerContext::withOwner($other, fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'FOREIGN')))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'GLOBAL')))
        ->toThrow(AuthorizationException::class)
        ->and($verifier->calls)->toBe(0)
        ->and(CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $leg->id)->count())->toBe(0);

    OwnerContext::withOwner($merchant, fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'OWNED'));

    expect($verifier->calls)->toBe(1)
        ->and(CreatorPayment::query()->withoutOwnerScope()->where('leg_id', $leg->id)->count())->toBe(1);
});

test('a bound creator payment verifier that rejects evidence cannot record a receipt', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => false]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'site_id' => $site->id,
        'payout_operator' => PayoutOperator::HostManual,
        'status' => LegStatus::Posted,
        'payout_minor' => 1000,
    ]);
    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return null;
        }
    });

    expect(fn () => app(RecordCreatorPayment::class)->execute($leg->id, 'REJECTED'))
        ->toThrow(InvalidArgumentException::class, 'Independent creator payment')
        ->and(CreatorPayment::query()->where('leg_id', $leg->id)->count())->toBe(0);
});

test('creator payment is bounded by the obligation net of posted adjustments', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => false]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'site_id' => $site->id,
        'payout_operator' => PayoutOperator::HostManual,
        'status' => LegStatus::Posted,
        'payout_minor' => 1000,
    ]);
    NetworkConversionLeg::factory()->forOffer($offer)->create([
        'site_id' => $site->id,
        'affiliate_id' => $leg->affiliate_id,
        'parent_leg_id' => $leg->id,
        'adjustment_sequence' => 1,
        'status' => LegStatus::Posted,
        'payout_operator' => PayoutOperator::HostManual,
        'commission_currency' => $leg->commission_currency,
        'commission_minor' => -600,
        'payout_minor' => -600,
    ]);
    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, $reference === 'OVER-NET' ? 500 : 400, $leg->commissionCurrency, CarbonImmutable::now());
        }
    });

    $action = app(RecordCreatorPayment::class);

    expect(fn () => $action->execute($leg->id, 'OVER-NET'))
        ->toThrow(InvalidArgumentException::class, 'exceeds')
        ->and($action->execute($leg->id, 'NET')->amount_minor)->toBe(400)
        ->and(CreatorPayment::query()->where('leg_id', $leg->id)->count())->toBe(1);
});

test('a fully paid host-manual leg reverses once through the ledger action', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => false]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'site_id' => $site->id,
        'payout_operator' => PayoutOperator::HostManual,
        'status' => LegStatus::Posted,
        'commission_minor' => 1000,
        'fee_minor' => 0,
        'payout_minor' => 1000,
    ]);
    app()->instance(CreatorPaymentVerifier::class, new class implements CreatorPaymentVerifier
    {
        public function verify(NetworkLegSnapshot $leg, string $reference): ?VerifiedCreatorPayment
        {
            return new VerifiedCreatorPayment($leg->id, (string) $leg->siteId, $leg->affiliateId, 'payer', 'provider', $reference, $reference, 1000, $leg->commissionCurrency, CarbonImmutable::now());
        }
    });
    app(RecordCreatorPayment::class)->execute($leg->id, 'PAID-CASH');

    $reversal = app(ReverseConversionLeg::class)->execute($leg->id, 'chargeback');
    $replay = app(ReverseConversionLeg::class)->execute($leg->id, 'chargeback');

    expect($reversal->parent_leg_id)->toBe($leg->id)
        ->and($replay->id)->toBe($reversal->id)
        ->and($leg->fresh()->status)->toBe(LegStatus::Reversed)
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->where('parent_leg_id', $leg->id)->count())->toBe(1)
        ->and(app(CreatorCommercialSummaryQuery::class)->for($leg->affiliate_id)[$leg->commission_currency]->verifiedHostPaidMinor)->toBe(1000);
});

test('invalid receipts remain unmatched including unmatched-only currencies', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['require_settled_for_payout' => false]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $creator = 'creator-unmatched-receipt';
    $leg = NetworkConversionLeg::factory()->forOffer($offer)->create([
        'affiliate_id' => $creator,
        'payout_operator' => PayoutOperator::HostManual,
        'status' => LegStatus::Posted,
        'commission_currency' => 'MYR',
        'payout_minor' => 1000,
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ]);
    $common = [
        'leg_id' => $leg->id,
        'site_id' => $site->id,
        'affiliate_id' => $creator,
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'amount_minor' => 500,
        'confirmed_at' => CarbonImmutable::now()->subSecond(),
    ];
    foreach ([
        ['reference' => 'VALID-REFERENCE', 'transaction_id' => 'valid', 'currency' => 'MYR', 'confirmation_key' => hash('sha256', json_encode(['bank', 'valid'], JSON_THROW_ON_ERROR))],
        ['reference' => 'INVALID-REFERENCE', 'transaction_id' => 'invalid', 'currency' => 'MYR', 'confirmation_key' => hash('sha256', 'tampered')],
        ['reference' => 'WRONG-CURRENCY-REFERENCE', 'transaction_id' => 'wrong-currency', 'currency' => 'USD', 'confirmation_key' => hash('sha256', json_encode(['bank', 'wrong-currency'], JSON_THROW_ON_ERROR))],
    ] as $attributes) {
        CreatorPayment::create(array_merge($common, $attributes));
    }

    $summary = app(CreatorCommercialSummaryQuery::class)->for($creator);

    expect($summary['MYR']->verifiedPaidMinor)->toBe(500)
        ->and($summary['MYR']->unmatchedPaymentMinor)->toBe(500)
        ->and($summary['MYR']->outstandingMinor)->toBe(500)
        ->and($summary['USD']->verifiedPaidMinor)->toBe(0)
        ->and($summary['USD']->unmatchedPaymentMinor)->toBe(500);
});
