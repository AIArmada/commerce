<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\CommissionPayerResolver;
use AIArmada\Affiliates\Data\CommissionPayerContext;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\ClaimScheduledPayout;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\States\Active;

function createPayoutTestAffiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'MP-' . uniqid(),
        'name' => 'Multi Currency Payout Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function recordApprovedConversion(Affiliate $affiliate, string $currency, int $commissionMinor): AffiliateConversion
{
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'MP-' . $currency . '-' . uniqid(),
        'value_minor' => $commissionMinor * 10,
        'commission_minor' => $commissionMinor,
        'commission_currency' => $currency,
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);

    app(ApplyConversionAccounting::class)->handle($conversion);

    return $conversion;
}

function balanceFor(Affiliate $affiliate, string $currency): AffiliateBalance
{
    return AffiliateBalance::query()
        ->where('affiliate_id', $affiliate->id)
        ->where('currency', $currency)
        ->firstOrFail();
}

describe('Multi-currency payouts', function (): void {
    test('CreatePayout rejects mixed-currency conversions', function (): void {
        $affiliate = createPayoutTestAffiliate();
        $usd = recordApprovedConversion($affiliate, 'USD', 1000);
        $myr = recordApprovedConversion($affiliate, 'MYR', 2000);

        expect(fn (): object => app(CreatePayout::class)->handle([$usd->id, $myr->id]))
            ->toThrow(InvalidArgumentException::class, 'only one currency');
    });

    test('CreatePayout rejects an explicit currency that mismatches the conversions', function (): void {
        $affiliate = createPayoutTestAffiliate();
        $usd = recordApprovedConversion($affiliate, 'USD', 1000);

        expect(fn (): object => app(CreatePayout::class)->handle([$usd->id], ['currency' => 'MYR']))
            ->toThrow(InvalidArgumentException::class, 'must match');
    });

    test('CreatePayout rejects approved conversions owned by non-commercial affiliates', function (): void {
        $affiliate = createPayoutTestAffiliate();
        $affiliate->forceFill(['purpose' => 'share_member'])->save();
        $conversion = recordApprovedConversion($affiliate, 'USD', 1000);

        expect(fn (): object => app(CreatePayout::class)->handle([$conversion->id]))
            ->toThrow(InvalidArgumentException::class, 'commercial-purpose');

        expect($conversion->fresh()->affiliate_payout_id)->toBeNull()
            ->and(balanceFor($affiliate, 'USD')->available_minor)->toBe(1000);
    });

    test('CreatePayout reserves only the matching currency balance', function (): void {
        $affiliate = createPayoutTestAffiliate();
        $usd = recordApprovedConversion($affiliate, 'USD', 1000);
        recordApprovedConversion($affiliate, 'MYR', 2000);

        $payout = app(CreatePayout::class)->handle([$usd->id]);

        expect($payout->currency)->toBe('USD')
            ->and($payout->total_minor)->toBe(1000)
            ->and(balanceFor($affiliate, 'USD')->available_minor)->toBe(0)
            ->and(balanceFor($affiliate, 'MYR')->available_minor)->toBe(2000);
    });

    test('scheduled claims isolate currency conversions, balances and pending payouts', function (): void {
        $affiliate = createPayoutTestAffiliate();
        recordApprovedConversion($affiliate, 'USD', 6000);
        $myr = recordApprovedConversion($affiliate, 'MYR', 8000);

        $usdOperation = ClaimScheduledPayout::run((string) $affiliate->id, 5000, 'test-payer', 'USD');
        expect($myr->fresh()->affiliate_payout_id)->toBeNull()
            ->and(ClaimScheduledPayout::run((string) $affiliate->id, 5000, 'test-payer', 'USD'))->toBeNull();

        $myrOperation = ClaimScheduledPayout::run((string) $affiliate->id, 5000, 'test-payer', 'MYR');

        expect($usdOperation->currency)->toBe('USD')
            ->and($usdOperation->amount_minor)->toBe(6000)
            ->and($myrOperation->currency)->toBe('MYR')
            ->and($myrOperation->amount_minor)->toBe(8000)
            ->and(balanceFor($affiliate, 'USD')->available_minor)->toBe(0)
            ->and(balanceFor($affiliate, 'MYR')->available_minor)->toBe(0);
    });

});

test('scheduled claims default to the affiliate currency when omitted', function (): void {
    $affiliate = createPayoutTestAffiliate();
    recordApprovedConversion($affiliate, 'USD', 6000);

    $operation = ClaimScheduledPayout::run((string) $affiliate->id, 5000, 'test-payer');

    expect($operation)->not->toBeNull()
        ->and(balanceFor($affiliate, 'USD')->available_minor)->toBe(0);
    expect(ClaimScheduledPayout::make()->isEligibleSnapshot((string) $affiliate->id, 5000, 'test-payer'))->toBeFalse();
});

test('posting fails closed without an explicit legal payer authority', function (): void {
    config()->set('affiliates.accounting.single_payer_reference', null);
    $affiliate = createPayoutTestAffiliate();

    expect(fn () => recordApprovedConversion($affiliate, 'USD', 6000))
        ->toThrow(LogicException::class, 'explicit host-approved payer authority');
    expect(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->count())->toBe(0);
});

test('same-currency obligations remain isolated by legal payer through reservation and release', function (): void {
    config()->set('affiliates.accounting.single_payer_reference', null);
    $resolver = new class implements CommissionPayerResolver
    {
        public string $payer = 'payer-a';

        public function resolve(CommissionPayerContext $context): string
        {
            return $this->payer;
        }
    };
    app()->instance(CommissionPayerResolver::class, $resolver);
    $affiliate = createPayoutTestAffiliate();
    $first = recordApprovedConversion($affiliate, 'USD', 6000);
    $resolver->payer = 'payer-b';
    $second = recordApprovedConversion($affiliate, 'USD', 8000);
    $reader = app(BalanceReader::class);

    expect($first->payer_reference)->toBe('payer-a')
        ->and($second->payer_reference)->toBe('payer-b')
        ->and($reader->find($affiliate->id, 'USD', 'payer-a')->availableMinor)->toBe(6000)
        ->and($reader->find($affiliate->id, 'USD', 'payer-b')->availableMinor)->toBe(8000);

    expect(fn () => app(CreatePayout::class)->handle([$first->id, $second->id]))
        ->toThrow(InvalidArgumentException::class, 'only one legal payer');
    expect(fn () => $first->forceFill(['payer_reference' => 'payer-b'])->save())
        ->toThrow(LogicException::class, 'immutable');

    $operation = ClaimScheduledPayout::run($affiliate->id, 5000, 'payer-a', 'USD');
    expect($operation)->not->toBeNull()
        ->and($operation->payer_reference)->toBe('payer-a')
        ->and($first->fresh()->affiliate_payout_id)->toBe($operation->affiliate_payout_id)
        ->and($second->fresh()->affiliate_payout_id)->toBeNull();

    $other = ClaimScheduledPayout::run($affiliate->id, 5000, 'payer-b', 'USD');
    expect($other)->not->toBeNull()
        ->and($other->payer_reference)->toBe('payer-b')
        ->and($other->payout_sequence)->toBe($operation->payout_sequence)
        ->and($other->operation_key)->not->toBe($operation->operation_key);

    app(UpdatePayoutStatus::class)->handle($operation->payout, CancelledPayout::value());
    expect($reader->find($affiliate->id, 'USD', 'payer-a')->availableMinor)->toBe(6000)
        ->and($reader->find($affiliate->id, 'USD', 'payer-b')->availableMinor)->toBe(0)
        ->and($first->fresh()->affiliate_payout_id)->toBeNull()
        ->and($second->fresh()->affiliate_payout_id)->toBe($other->affiliate_payout_id);
});
