<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\MerchantCreditAuthorization;
use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AllocateMerchantCredit;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantCreditAllocation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

test('an operator reference alone cannot settle an issued merchant statement', function (): void {
    app()->forgetInstance(MerchantPaymentVerifier::class);
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->status)->toBe(SettlementStatus::Issued)
        ->and($statement->fresh()->hasConfirmedPayment())->toBeFalse();
});

test('payment evidence must cover the precise statement, site and currency without overpayment', function (string $mismatch): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    app()->instance(MerchantPaymentVerifier::class, new class($mismatch) implements MerchantPaymentVerifier
    {
        public function __construct(private readonly string $mismatch) {}

        public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
        {
            return new VerifiedMerchantPayment(
                $this->mismatch === 'statement' ? 'another-statement' : $statement->id,
                $this->mismatch === 'site' ? 'another-site' : $statement->siteId,
                'provider',
                'transaction',
                $reference,
                $this->mismatch === 'zero' ? 0 : ($this->mismatch === 'amount' ? 1001 : $statement->commissionMinor),
                $this->mismatch === 'currency' ? 'USD' : $statement->currency,
                $this->mismatch === 'future' ? CarbonImmutable::now()->addDay() : CarbonImmutable::now()->startOfSecond(),
            );
        }
    });

    expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->status)->toBe(SettlementStatus::Issued);
})->with(['statement', 'site', 'amount', 'currency', 'zero', 'future']);

test('a bound merchant payment verifier that rejects evidence cannot settle a statement', function (): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    app()->instance(MerchantPaymentVerifier::class, new class implements MerchantPaymentVerifier
    {
        public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
        {
            return null;
        }
    });

    expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'REJECTED'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->status)->toBe(SettlementStatus::Issued)
        ->and($statement->fresh()->payments()->count())->toBe(0);
});

test('a paid statement cannot be voided', function (): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    $paid = app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-PAID');

    expect($paid->status)->toBe(SettlementStatus::Paid)
        ->and(fn () => app(VoidMerchantStatement::class)->execute((string) $paid->getKey()))
        ->toThrow(InvalidArgumentException::class, 'Paid or void statements cannot be voided.')
        ->and($paid->fresh()->status)->toBe(SettlementStatus::Paid);
});

test('verified payment is durable and cannot settle another statement', function (): void {
    $first = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    $second = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    $action = app(RecordMerchantPayment::class);
    $paid = $action->execute((string) $first->getKey(), 'WIRE');

    expect($paid->hasConfirmedPayment())->toBeTrue()
        ->and($paid->payments()->sole()->provider)->toBe('test-provider')
        ->and($action->execute((string) $first->getKey(), 'WIRE')->payments()->sole()->confirmation_key)->toBe($paid->payments()->sole()->confirmation_key)
        ->and(fn () => $action->execute((string) $second->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'already allocated')
        ->and($second->fresh()->status)->toBe(SettlementStatus::Issued);
});

test('issued statement terms and verified settlement evidence cannot be rewritten', function (): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    expect(fn () => $statement->forceFill(['commission_minor' => 1])->save())
        ->toThrow(LogicException::class, 'Issued merchant statement terms are immutable.');

    $paid = app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-IMMUTABLE');

    expect($paid->hasConfirmedPayment())->toBeTrue()
        ->and(fn () => $paid->payments()->sole()->forceFill(['transaction_id' => 'rewritten'])->save())
        ->toThrow(LogicException::class, 'Verified merchant payment evidence is immutable.');

    MerchantPayment::query()->where('statement_id', $paid->id)->update(['confirmation_key' => str_repeat('0', 64)]);

    expect($paid->fresh()->hasConfirmedPayment())->toBeFalse()
        ->and(fn () => app(RecordMerchantPayment::class)->execute((string) $paid->getKey(), 'WIRE-IMMUTABLE'))
        ->toThrow(InvalidArgumentException::class, 'Recorded settlement lacks independent payment confirmation.');
});

test('paid fixtures allocate distinct valid confirmation identities per statement', function (): void {
    $statements = MerchantStatement::factory()->paid()->count(2)->create(['commission_minor' => 1000]);

    expect(MerchantPayment::query()->whereIn('statement_id', $statements->modelKeys())->distinct()->count('confirmation_key'))->toBe(2)
        ->and($statements->every(fn (MerchantStatement $statement): bool => $statement->hasConfirmedPayment()))->toBeTrue();
});

test('verified partial receipts are allocated once and settle only the exact outstanding amount', function (): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    app()->instance(MerchantPaymentVerifier::class, new class implements MerchantPaymentVerifier
    {
        public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
        {
            return new VerifiedMerchantPayment(
                $statement->id,
                $statement->siteId,
                'provider',
                $reference,
                $reference,
                $reference === 'FIRST' ? 400 : ($reference === 'EXCESS' ? 601 : 600),
                $statement->currency,
                CarbonImmutable::now()->startOfSecond(),
            );
        }
    });

    $action = app(RecordMerchantPayment::class);
    $partial = $action->execute($statement->id, 'FIRST');

    expect($partial->status)->toBe(SettlementStatus::Issued)
        ->and($partial->received_minor)->toBe(400)
        ->and($partial->hasConfirmedPayment())->toBeFalse()
        ->and($partial->paid_at)->toBeNull()
        ->and($action->execute($statement->id, 'FIRST')->received_minor)->toBe(400)
        ->and(fn () => app(VoidMerchantStatement::class)->execute($statement->id))
        ->toThrow(InvalidArgumentException::class, 'verified payments')
        ->and(fn () => $action->execute($statement->id, 'EXCESS'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->received_minor)->toBe(400)
        ->and($statement->payments()->count())->toBe(1);

    $paid = $action->execute($statement->id, 'SECOND');

    expect($paid->status)->toBe(SettlementStatus::Paid)
        ->and($paid->received_minor)->toBe(1000)
        ->and($paid->hasConfirmedPayment())->toBeTrue()
        ->and($paid->payments()->count())->toBe(2)
        ->and($action->execute($statement->id, 'FIRST')->received_minor)->toBe(1000)
        ->and($action->execute($statement->id, 'SECOND')->received_minor)->toBe(1000);
});

test('merchant payment verification occurs outside the allocation transaction and rechecks current state', function (bool $voidDuringVerification): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    $baseline = DB::transactionLevel();

    app()->instance(MerchantPaymentVerifier::class, new class($baseline, $voidDuringVerification) implements MerchantPaymentVerifier
    {
        public function __construct(private readonly int $baseline, private readonly bool $voidDuringVerification) {}

        public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
        {
            expect(DB::transactionLevel())->toBe($this->baseline);

            if ($this->voidDuringVerification) {
                app(VoidMerchantStatement::class)->execute($statement->id);
            }

            return new VerifiedMerchantPayment(
                $statement->id,
                $statement->siteId,
                'provider',
                'outside-lock-transaction',
                $reference,
                $statement->commissionMinor,
                $statement->currency,
                CarbonImmutable::now()->startOfSecond(),
            );
        }
    });

    $action = app(RecordMerchantPayment::class);
    if ($voidDuringVerification) {
        expect(fn () => $action->execute($statement->id, 'WIRE'))
            ->toThrow(InvalidArgumentException::class, 'Only issued statements')
            ->and($statement->fresh()->status)->toBe(SettlementStatus::Void)
            ->and($statement->payments()->count())->toBe(0)
            ->and($statement->fresh()->received_minor)->toBe(0);

        return;
    }

    expect($action->execute($statement->id, 'WIRE')->hasConfirmedPayment())->toBeTrue()
        ->and($statement->payments()->count())->toBe(1);
})->with([false, true]);

test('authorized credit allocations remain separate from cash receipts and cannot be allocated twice', function (): void {
    $credit = MerchantStatement::factory()->issued()->create(['commission_minor' => -600]);
    $statement = MerchantStatement::factory()->issued()->create(['site_id' => $credit->site_id, 'commission_minor' => 1000]);

    $action = app(AllocateMerchantCredit::class);
    expect(fn () => $action->execute($credit->id, $statement->id, 400, 'AUTH-1'))
        ->toThrow(InvalidArgumentException::class, 'independent authorization');

    app()->instance(MerchantCreditAuthorization::class, new class implements MerchantCreditAuthorization
    {
        public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool
        {
            return true;
        }
    });
    $action = app(AllocateMerchantCredit::class);

    $partial = $action->execute($credit->id, $statement->id, 400, 'AUTH-1');
    expect($partial->status)->toBe(SettlementStatus::Issued)
        ->and($partial->outstandingMinor())->toBe(600)
        ->and($credit->fresh()->availableCreditMinor())->toBe(200)
        ->and($partial->received_minor)->toBe(0)
        ->and($action->execute($credit->id, $statement->id, 400, 'AUTH-1')->credit_applied_minor)->toBe(400)
        ->and(MerchantCreditAllocation::query()->count())->toBe(1)
        ->and(fn () => $action->execute($credit->id, $statement->id, 401, 'AUTH-1'))->toThrow(InvalidArgumentException::class, 'conflicts')
        ->and(fn () => $action->execute($credit->id, $statement->id, 201, 'AUTH-2'))->toThrow(InvalidArgumentException::class, 'exceeds');

    app()->instance(MerchantPaymentVerifier::class, new class implements MerchantPaymentVerifier
    {
        public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
        {
            return new VerifiedMerchantPayment(
                $statement->id,
                $statement->siteId,
                'provider',
                $reference,
                $reference,
                600,
                $statement->currency,
                CarbonImmutable::now()->startOfSecond(),
            );
        }
    });

    $settled = app(RecordMerchantPayment::class)->execute($statement->id, 'WIRE-CREDIT');

    expect($settled->status)->toBe(SettlementStatus::CreditSettled)
        ->and($settled->hasConfirmedCreditSettlement())->toBeTrue()
        ->and($settled->hasConfirmedPayment())->toBeFalse()
        ->and($settled->paid_at)->toBeNull()
        ->and($settled->received_minor)->toBe(600)
        ->and($settled->credit_applied_minor)->toBe(400)
        ->and($settled->outstandingMinor())->toBe(0)
        ->and(fn () => app(VoidMerchantStatement::class)->execute($credit->id))->toThrow(InvalidArgumentException::class, 'allocated credits');
});

test('authorized credit allocation rejects cross merchant and currency and rolls back cancelled writes', function (): void {
    app()->instance(MerchantCreditAuthorization::class, new class implements MerchantCreditAuthorization
    {
        public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool
        {
            return true;
        }
    });

    $credit = MerchantStatement::factory()->issued()->create(['commission_minor' => -1000]);
    $otherSite = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    $otherCurrency = MerchantStatement::factory()->issued()->create(['site_id' => $credit->site_id, 'commission_minor' => 1000, 'currency' => 'USD']);
    $statement = MerchantStatement::factory()->issued()->create(['site_id' => $credit->site_id, 'commission_minor' => 1000]);

    $action = app(AllocateMerchantCredit::class);
    expect(fn () => $action->execute($credit->id, $otherSite->id, 1000, 'WRONG-SITE'))->toThrow(InvalidArgumentException::class, 'same merchant')
        ->and(fn () => $action->execute($credit->id, $otherCurrency->id, 1000, 'WRONG-CURRENCY'))->toThrow(InvalidArgumentException::class, 'same merchant');

    $veto = true;
    MerchantStatement::saving(static function (MerchantStatement $candidate) use ($statement, &$veto): bool {
        return ! ($veto && $candidate->id === $statement->id && $candidate->isDirty('credit_applied_minor'));
    });

    expect(fn () => $action->execute($credit->id, $statement->id, 1000, 'FULL-CREDIT'))->toThrow(LogicException::class, 'cancelled')
        ->and($credit->fresh()->credit_allocated_minor)->toBe(0)
        ->and($statement->fresh()->credit_applied_minor)->toBe(0)
        ->and(MerchantCreditAllocation::query()->count())->toBe(0);

    $veto = false;
    $settled = $action->execute($credit->id, $statement->id, 1000, 'FULL-CREDIT');

    expect($settled->status)->toBe(SettlementStatus::CreditSettled)
        ->and($settled->hasConfirmedCreditSettlement())->toBeTrue()
        ->and($settled->hasConfirmedPayment())->toBeFalse()
        ->and($settled->received_minor)->toBe(0)
        ->and($credit->fresh()->availableCreditMinor())->toBe(0)
        ->and($action->execute($credit->id, $statement->id, 1000, 'FULL-CREDIT')->status)->toBe(SettlementStatus::CreditSettled);
});

test('credit authorization is outside allocation locks and cannot authorize changed statement terms', function (): void {
    $credit = MerchantStatement::factory()->issued()->create(['commission_minor' => -1000]);
    $statement = MerchantStatement::factory()->issued()->create(['site_id' => $credit->site_id, 'commission_minor' => 1000]);
    $baseline = DB::transactionLevel();

    app()->instance(MerchantCreditAuthorization::class, new class($baseline) implements MerchantCreditAuthorization
    {
        public function __construct(private readonly int $baseline) {}

        public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool
        {
            expect(DB::transactionLevel())->toBe($this->baseline);
            MerchantStatement::query()->whereKey($statement->id)->update(['commission_minor' => 1200]);

            return true;
        }
    });

    expect(fn () => app(AllocateMerchantCredit::class)->execute($credit->id, $statement->id, 400, 'STALE-AUTH'))
        ->toThrow(InvalidArgumentException::class, 'no longer matches')
        ->and(MerchantCreditAllocation::query()->count())->toBe(0)
        ->and($credit->fresh()->credit_allocated_minor)->toBe(0)
        ->and($statement->fresh()->credit_applied_minor)->toBe(0);
});

test('credit allocation by another owner cannot allocate or mutate statements', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    [$credit, $statement] = OwnerContext::withOwner($owner, function () use ($owner): array {
        $credit = MerchantStatement::factory()->issued()->forOwner($owner)->create(['commission_minor' => -1000]);

        return [$credit, MerchantStatement::factory()->issued()->forOwner($owner)->create(['site_id' => $credit->site_id, 'commission_minor' => 1000])];
    });
    app()->instance(MerchantCreditAuthorization::class, new class implements MerchantCreditAuthorization
    {
        public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool
        {
            return true;
        }
    });

    expect(fn () => OwnerContext::withOwner($other, fn () => app(AllocateMerchantCredit::class)->execute($credit->id, $statement->id, 400, 'FOREIGN-CREDIT')))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn () => app(AllocateMerchantCredit::class)->execute($credit->id, $statement->id, 400, 'GLOBAL-CREDIT')))
        ->toThrow(AuthorizationException::class)
        ->and(MerchantCreditAllocation::query()->withoutOwnerScope()->count())->toBe(0)
        ->and($credit->fresh()->credit_allocated_minor)->toBe(0)
        ->and($statement->fresh()->credit_applied_minor)->toBe(0);
});
