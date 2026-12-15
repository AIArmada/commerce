<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\PayoutProcessorInterface;
use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Data\PayoutRequest;
use AIArmada\Affiliates\Data\PayoutResult;
use AIArmada\Affiliates\Data\PayoutSettlementSubject;
use AIArmada\Affiliates\Data\PayoutStatusResult;
use AIArmada\Affiliates\Data\VerifiedPayoutSettlement;
use AIArmada\Affiliates\Drivers\Payouts\PayoutProcessorFactory;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\PayoutMethodType;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReversal;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ReversalLeaseProbeProcessor implements PayoutProcessorInterface
{
    public int $cancellations = 0;

    public int $cancelTransactionLevel = -1;

    public array $cancelDetails = [];

    public function __construct(private readonly bool $result = true) {}

    public function process(PayoutRequest $payout): PayoutResult
    {
        return PayoutResult::failure('not used');
    }

    public function getStatus(PayoutRequest $payout): PayoutStatusResult
    {
        return new PayoutStatusResult('unknown');
    }

    public function cancel(PayoutRequest $payout): bool
    {
        $this->cancellations++;
        $this->cancelTransactionLevel = DB::transactionLevel();
        $this->cancelDetails = $payout->methodDetails;

        return $this->result;
    }

    public function getEstimatedArrival(PayoutRequest $payout): ?DateTimeInterface
    {
        return null;
    }

    public function getFees(int $amountMinor, string $currency): int
    {
        return 0;
    }

    public function validateDetails(array $details): array
    {
        return [];
    }

    public function getIdentifier(): string
    {
        return 'reversal_probe';
    }
}

function createReversalLeasePayout(): AffiliatePayout
{
    $affiliate = Affiliate::create([
        'code' => 'REVLEASE-' . uniqid(),
        'name' => 'Reversal Lease Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $method = AffiliatePayoutMethod::create([
        'affiliate_id' => $affiliate->getKey(),
        'type' => PayoutMethodType::StripeConnect,
        'details' => ['stripe_account_id' => 'acct_123456'],
        'is_default' => true,
    ]);

    $operation = AffiliatePayoutOperation::create([
        'affiliate_id' => $affiliate->getKey(),
        'operation_key' => 'reversal:' . uniqid(),
        'status' => 'submitted',
        'provider_method_type' => 'stripe_connect',
        'provider_route_reference' => 'single-payer',
        'provider_method_fingerprint' => hash('sha256', json_encode([$method->getKey(), $method->details], JSON_THROW_ON_ERROR)),
        'provider_method_snapshot' => ['id' => $method->getKey(), 'details' => $method->details],
        'amount_minor' => 10000,
        'currency' => 'USD',
        'claimed_at' => now(),
    ]);

    $payout = AffiliatePayout::create([
        'affiliate_payout_operation_id' => $operation->getKey(),
        'reference' => 'REVLEASE-' . uniqid(),
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->getKey(),
        'total_minor' => 10000,
        'currency' => 'USD',
        'status' => ProcessingPayout::class,
        'external_reference' => 'tr_reversal',
    ]);

    $operation->forceFill(['affiliate_payout_id' => $payout->getKey()])->save();

    return $payout;
}

function useReversalProbe(ReversalLeaseProbeProcessor $processor): void
{
    $factory = new PayoutProcessorFactory;
    $factory->register(PayoutMethodType::StripeConnect->value, ReversalLeaseProbeProcessor::class);
    app()->instance(PayoutProcessorRegistry::class, $factory);
    app()->instance(ReversalLeaseProbeProcessor::class, $processor);
}

test('reversal keeps provider transport outside the database transaction and releases the payout', function (): void {
    $payout = createReversalLeasePayout();
    $probe = new ReversalLeaseProbeProcessor;
    useReversalProbe($probe);
    $baselineTransactionLevel = DB::transactionLevel();
    AffiliatePayoutMethod::query()->where('affiliate_id', $payout->payee_id)->delete();
    $verifier = Mockery::mock(PayoutSettlementVerifier::class);
    $verifier->shouldReceive('verify')->once()->andReturnUsing(function (PayoutSettlementSubject $subject, string $outcome, ?string $reference) use ($baselineTransactionLevel): VerifiedPayoutSettlement {
        expect(DB::transactionLevel())->toBe($baselineTransactionLevel);

        return new VerifiedPayoutSettlement($subject, $outcome, 'fixture', $subject->id, (string) $reference, CarbonImmutable::now());
    });
    app()->instance(PayoutSettlementVerifier::class, $verifier);

    expect(app(PayoutReversal::class)->reverse((string) $payout->getKey()))->toBeTrue();

    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id)->fresh();

    expect($probe->cancellations)->toBe(1)
        ->and($probe->cancelTransactionLevel)->toBe($baselineTransactionLevel)
        ->and($probe->cancelDetails)->toBe(['stripe_account_id' => 'acct_123456'])
        ->and($payout->fresh()->status->equals(FailedPayout::class))->toBeTrue()
        ->and($operation->status)->toBe('reversed');
});

test('an active reversal lease blocks overlapping provider calls', function (): void {
    $payout = createReversalLeasePayout();
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $operation->forceFill([
        'status' => 'reversing',
        'lease_expires_at' => CarbonImmutable::now()->addMinutes(5),
    ])->save();

    $probe = new ReversalLeaseProbeProcessor;
    useReversalProbe($probe);

    expect(app(PayoutReversal::class)->reverse((string) $payout->getKey()))->toBeFalse()
        ->and($probe->cancellations)->toBe(0)
        ->and($payout->fresh()->status->equals(ProcessingPayout::class))->toBeTrue();
});

test('an ambiguous reversal keeps the payout reserved for an idempotent reversal retry', function (): void {
    $payout = createReversalLeasePayout();
    $probe = new ReversalLeaseProbeProcessor(false);
    useReversalProbe($probe);

    expect(app(PayoutReversal::class)->reverse((string) $payout->getKey()))->toBeFalse();

    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id)->fresh();

    expect($payout->fresh()->status->equals(ProcessingPayout::class))->toBeTrue()
        ->and($operation->status)->toBe('reversing')
        ->and($operation->last_error_code)->toBe('REVERSAL_OUTCOME_UNKNOWN')
        ->and($operation->lease_expires_at)->toBeNull();
});

test('reversal refuses inconsistent provider reference evidence', function (): void {
    $payout = createReversalLeasePayout();
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $operation->forceFill(['provider_reference' => 'unrelated-transfer'])->save();
    $probe = new ReversalLeaseProbeProcessor;
    useReversalProbe($probe);

    expect(app(PayoutReversal::class)->reverse($payout->id))->toBeFalse()
        ->and($probe->cancellations)->toBe(0)
        ->and($operation->fresh()->status)->toBe('submitted')
        ->and($payout->fresh()->status->equals(ProcessingPayout::class))->toBeTrue();
});

test('cancelled reversal writes cannot report success or release the payout', function (string $stage): void {
    $payout = createReversalLeasePayout();
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $probe = new ReversalLeaseProbeProcessor($stage !== 'unknown');
    useReversalProbe($probe);
    $veto = true;

    AffiliatePayoutOperation::saving(static function (AffiliatePayoutOperation $candidate) use ($stage, &$veto): bool {
        return ! ($veto && match ($stage) {
            'claim' => $candidate->isDirty('status') && $candidate->status === 'reversing',
            'unknown' => $candidate->isDirty('last_error_code') && $candidate->last_error_code === 'REVERSAL_OUTCOME_UNKNOWN',
            'terminal' => $candidate->isDirty('status') && $candidate->status === 'reversed',
        });
    });

    expect(fn (): bool => app(PayoutReversal::class)->reverse($payout->id))->toThrow(LogicException::class, 'cancelled')
        ->and($probe->cancellations)->toBe($stage === 'claim' ? 0 : 1)
        ->and($payout->fresh()->status->equals(ProcessingPayout::class))->toBeTrue()
        ->and($operation->fresh()->status)->toBe($stage === 'claim' ? 'submitted' : 'reversing')
        ->and($operation->fresh()->funds_released_at)->toBeNull();

    $veto = false;
    $operation->refresh()->forceFill(['lease_expires_at' => null])->save();
    useReversalProbe(new ReversalLeaseProbeProcessor);

    expect(app(PayoutReversal::class)->reverse($payout->id))->toBeTrue()
        ->and($operation->fresh()->status)->toBe('reversed')
        ->and($payout->fresh()->status->equals(FailedPayout::class))->toBeTrue();
})->with(['claim', 'unknown', 'terminal']);

test('reversal refuses a surrounding financial transaction before provider cancellation', function (): void {
    $payout = createReversalLeasePayout();
    $probe = new ReversalLeaseProbeProcessor;
    useReversalProbe($probe);

    expect(fn () => DB::transaction(fn () => app(PayoutReversal::class)->reverse($payout->id)))
        ->toThrow(PayoutCompletionBlockedException::class, 'transaction boundary')
        ->and($probe->cancellations)->toBe(0)
        ->and($payout->fresh()->status->equals(ProcessingPayout::class))->toBeTrue();
});
