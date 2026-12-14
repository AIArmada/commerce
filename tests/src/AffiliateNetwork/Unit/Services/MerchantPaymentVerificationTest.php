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
