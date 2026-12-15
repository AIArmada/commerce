<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Data\PayoutSettlementSubject;
use AIArmada\Affiliates\Data\VerifiedPayoutSettlement;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\Queries\PayoutOperationQuery;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\CommerceSupport\Support\ExternalCallBoundary;
use Throwable;

final class VerifyPayoutSettlement
{
    public function preview(AffiliatePayout $payout, string $outcome, ?string $reference, ?string $providerLease = null): ?VerifiedPayoutSettlement
    {
        if (! app()->bound(PayoutSettlementVerifier::class)) {
            return null;
        }

        $operation = PayoutOperationQuery::forPayout($payout, $payout->owner)->first();

        if (! PayoutOperationQuery::matchesPayout($payout, $operation)
            || ($payout->external_reference !== null && $operation?->provider_reference !== null && $payout->external_reference !== $operation->provider_reference)
            || ! $payout->status->canTransitionTo(PayoutStatus::resolveStateClassFor($outcome, $payout))
            || ($operation !== null && in_array($operation->status, ['submitting', 'submitted', 'unknown', 'reversing'], true)
                && $operation->lease_expires_at?->isFuture() && $operation->lease_expires_at->toISOString() !== $providerLease)
            || ($providerLease !== null && $operation?->lease_expires_at?->toISOString() !== $providerLease)) {
            return null;
        }

        if (! ExternalCallBoundary::isOpen($payout->getConnection())) {
            throw new PayoutCompletionBlockedException('Independent payout settlement verification requires an outermost committed transaction boundary.');
        }

        $subject = $this->subject($payout, $operation);

        try {
            return app(PayoutSettlementVerifier::class)->verify($subject, $outcome, $reference ?? $subject->externalReference);
        } catch (Throwable $exception) {
            throw new PayoutCompletionBlockedException('Independent payout settlement verification did not complete.', previous: $exception);
        }
    }

    public function record(AffiliatePayout $payout, ?AffiliatePayoutOperation $operation, ?VerifiedPayoutSettlement $proof, string $outcome, ?string $reference): void
    {
        if ($proof === null || ! $proof->matches($this->subject($payout, $operation), $outcome, $reference)
            || ($payout->external_reference !== null && $operation?->provider_reference !== null && $payout->external_reference !== $operation->provider_reference)) {
            throw new PayoutCompletionBlockedException('Independent payout settlement evidence matching the current obligation is required.');
        }

        if (AffiliatePayout::query()->withoutOwnerScope()
            ->where('settlement_confirmation_key', $proof->key())
            ->where('id', '!=', $payout->id)->exists()) {
            throw new PayoutCompletionBlockedException('Payout settlement evidence is already allocated.');
        }

        $payout->forceFill([
            'external_reference' => $proof->reference,
            'settlement_confirmation_key' => $proof->key(),
            'settlement_evidence' => [
                'subject_fingerprint' => $proof->subject->fingerprint(),
                'subject' => get_object_vars($proof->subject),
                'outcome' => $proof->outcome,
                'provider' => $proof->provider,
                'transaction_id' => $proof->transactionId,
                'reference' => $proof->reference,
                'confirmed_at' => $proof->confirmedAt->toIso8601String(),
            ],
        ]);
    }

    private function subject(AffiliatePayout $payout, ?AffiliatePayoutOperation $operation): PayoutSettlementSubject
    {
        return new PayoutSettlementSubject(
            id: $payout->id,
            operationId: $payout->affiliate_payout_operation_id,
            payerReference: $payout->payer_reference,
            payeeType: $payout->payee_type,
            payeeId: $payout->payee_id,
            ownerType: $payout->owner_type,
            ownerId: $payout->owner_id,
            amountMinor: $payout->total_minor,
            currency: $payout->currency,
            conversionCount: $payout->conversion_count,
            status: $payout->status->getValue(),
            operationStatus: $operation?->status,
            routeReference: $operation?->provider_route_reference,
            methodFingerprint: $operation?->provider_method_fingerprint,
            externalReference: $payout->external_reference ?? $operation?->provider_reference,
            leaseExpiresAt: $operation?->lease_expires_at?->toISOString(),
            createdAt: $payout->created_at?->toISOString(),
        );
    }
}
