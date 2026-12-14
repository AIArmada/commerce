<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final class MarkMerchantStatementPaid
{
    public function __construct(
        private readonly SitesApi $sites,
        private readonly FulfillConversionLeg $fulfillConversionLeg,
        private readonly ?MerchantPaymentVerifier $verifier = null,
    ) {}

    public function execute(string $statementId, string $paymentReference): MerchantStatement
    {
        $paymentReference = mb_trim($paymentReference);

        if ($paymentReference === '' || mb_strlen($paymentReference) > 255) {
            throw new InvalidArgumentException('A nonempty payment reference of at most 255 characters is required.');
        }

        $connection = (new MerchantStatement)->getConnection();

        if ($connection !== (new NetworkConversionLeg)->getConnection()) {
            throw new LogicException('Merchant statement operations require a shared database connection.');
        }

        $statement = $connection->transaction(function () use ($statementId, $paymentReference): MerchantStatement {
            $statement = MerchantStatement::ownerScopeConfig()->enabled
                ? OwnerWriteGuard::findOrFailForOwner(MerchantStatement::class, $statementId, lockForUpdate: true)
                : MerchantStatement::query()->whereKey($statementId)->lockForUpdate()->firstOrFail();

            if ($statement->status === SettlementStatus::Paid) {
                if ($statement->payment_reference !== $paymentReference) {
                    throw new InvalidArgumentException('Payment reference conflicts with the recorded settlement.');
                }

                if (! $statement->hasConfirmedPayment()) {
                    throw new InvalidArgumentException('Recorded settlement lacks independent payment confirmation.');
                }

                return $statement;
            }

            if ($statement->status !== SettlementStatus::Issued) {
                throw new InvalidArgumentException('Only issued statements can be marked paid.');
            }

            $payment = $this->verifier?->verify($statement->toSummary(), $paymentReference);

            if ($payment === null
                || $payment->statementId !== (string) $statement->getKey()
                || $payment->siteId !== $statement->site_id
                || $payment->reference !== $paymentReference
                || $payment->currency !== $statement->currency
                || $payment->amountMinor !== $statement->commission_minor
                || $payment->amountMinor <= 0
                || mb_trim($payment->provider) === ''
                || mb_strlen($payment->provider) > 255
                || mb_trim($payment->transactionId) === ''
                || mb_strlen($payment->transactionId) > 255
                || $payment->confirmedAt->isAfter(CarbonImmutable::now())) {
                throw new InvalidArgumentException('Independent payment confirmation matching the statement is required.');
            }

            if (MerchantStatement::query()->withoutGlobalScopes()
                ->where('payment_confirmation_key', $payment->key())->exists()) {
                throw new InvalidArgumentException('Payment confirmation is already allocated to another statement.');
            }

            if (! $statement->forceFill([
                'status' => SettlementStatus::Paid,
                'paid_at' => $payment->confirmedAt,
                'payment_reference' => $paymentReference,
                'payment_confirmation_key' => $payment->key(),
                'payment_provider' => $payment->provider,
                'payment_transaction_id' => $payment->transactionId,
            ])->save()) {
                throw new LogicException('Payment confirmation persistence was cancelled.');
            }

            return $statement;
        });

        $this->fulfillAttachedLegs($statement);

        return $statement->refresh();
    }

    private function fulfillAttachedLegs(MerchantStatement $statement): void
    {
        $site = $this->sites->findByIdUnscoped((string) $statement->site_id);

        if ($site === null || ! $site->requireSettledForPayout) {
            return;
        }

        $ids = NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->where('statement_id', $statement->getKey())
            ->where('site_id', $statement->site_id)
            ->where('status', LegStatus::Posted)
            ->where('payout_operator', PayoutOperator::AffiliateLedger)
            ->where(static fn ($query) => $query->whereNull('parent_leg_id')->orWhereNotNull('adjustment_sequence'))
            ->whereNull('fulfilled_at')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        foreach ($ids as $id) {
            $this->fulfillConversionLeg->execute($id);
        }
    }
}
