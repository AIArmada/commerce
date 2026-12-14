<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\MarkMerchantStatementPaid;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use Carbon\CarbonImmutable;

test('an operator reference alone cannot settle an issued merchant statement', function (): void {
    app()->forgetInstance(MerchantPaymentVerifier::class);
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    expect(fn () => app(MarkMerchantStatementPaid::class)->execute((string) $statement->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->status)->toBe(SettlementStatus::Issued)
        ->and($statement->fresh()->hasConfirmedPayment())->toBeFalse();
});

test('payment evidence must cover the precise statement, site, currency and amount', function (string $mismatch): void {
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
                $this->mismatch === 'amount' ? 999 : $statement->commissionMinor,
                $this->mismatch === 'currency' ? 'USD' : $statement->currency,
                CarbonImmutable::now()->startOfSecond(),
            );
        }
    });

    expect(fn () => app(MarkMerchantStatementPaid::class)->execute((string) $statement->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation')
        ->and($statement->fresh()->status)->toBe(SettlementStatus::Issued);
})->with(['statement', 'site', 'amount', 'currency']);

test('verified payment is durable and cannot settle another statement', function (): void {
    $first = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);
    $second = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    $action = app(MarkMerchantStatementPaid::class);
    $paid = $action->execute((string) $first->getKey(), 'WIRE');

    expect($paid->hasConfirmedPayment())->toBeTrue()
        ->and($paid->payment_provider)->toBe('test-provider')
        ->and($action->execute((string) $first->getKey(), 'WIRE')->payment_confirmation_key)->toBe($paid->payment_confirmation_key)
        ->and(fn () => $action->execute((string) $second->getKey(), 'WIRE'))
        ->toThrow(InvalidArgumentException::class, 'already allocated')
        ->and($second->fresh()->status)->toBe(SettlementStatus::Issued);
});

test('issued statement terms and verified settlement evidence cannot be rewritten', function (): void {
    $statement = MerchantStatement::factory()->issued()->create(['commission_minor' => 1000]);

    expect(fn () => $statement->forceFill(['commission_minor' => 1])->save())
        ->toThrow(LogicException::class, 'Issued merchant statement terms are immutable.');

    $paid = app(MarkMerchantStatementPaid::class)->execute((string) $statement->getKey(), 'WIRE-IMMUTABLE');

    expect($paid->hasConfirmedPayment())->toBeTrue()
        ->and(fn () => $paid->forceFill(['payment_transaction_id' => 'rewritten'])->save())
        ->toThrow(LogicException::class, 'Terminal merchant statement settlement evidence is immutable.');

    MerchantStatement::query()->whereKey($paid->getKey())->update(['payment_confirmation_key' => str_repeat('0', 64)]);

    expect($paid->fresh()->hasConfirmedPayment())->toBeFalse()
        ->and(fn () => app(MarkMerchantStatementPaid::class)->execute((string) $paid->getKey(), 'WIRE-IMMUTABLE'))
        ->toThrow(InvalidArgumentException::class, 'Recorded settlement lacks independent payment confirmation.');
});

test('paid fixtures allocate distinct valid confirmation identities per statement', function (): void {
    $statements = MerchantStatement::factory()->paid()->count(2)->create(['commission_minor' => 1000]);

    expect($statements->pluck('payment_confirmation_key')->unique()->count())->toBe(2)
        ->and($statements->every(fn (MerchantStatement $statement): bool => $statement->hasConfirmedPayment()))->toBeTrue();
});
