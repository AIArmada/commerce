<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServiceAttributionEvidenceReader;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServicePaymentEvidenceReader;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use Carbon\CarbonImmutable;

final readonly class ResolvePhysicalServiceEvidence implements MerchantEventEvidenceVerifier
{
    public function __construct(
        private PhysicalServicePaymentEvidenceReader $payments,
        private PhysicalServiceAttributionEvidenceReader $attribution,
    ) {}

    public function verify(string $scopeReference, string $externalReference, string $eventType): ?VerifiedMerchantEvent
    {
        if (! VerifiedMerchantEvent::isPaidServiceType($eventType) || ! $this->reference($scopeReference) || ! $this->reference($externalReference)) {
            return null;
        }

        $payment = $this->payments->read($scopeReference, $externalReference, $eventType);

        if ($payment === null || ! $payment->settled
            || $payment->scopeReference !== $scopeReference || $payment->externalReference !== $externalReference || $payment->eventType !== $eventType
            || ! $this->reference($payment->provider) || ! $this->reference($payment->providerEventId)
            || ! $this->reference($payment->evidenceReference)
            || $payment->paidMinor <= 0 || $payment->eligibleMinor <= 0 || $payment->eligibleMinor > $payment->paidMinor
            || $payment->occurredAt > CarbonImmutable::now() || preg_match('/^[A-Z]{3}$/D', $payment->currency) !== 1) {
            return null;
        }

        $allocation = $payment->invoiceAllocation;
        if ($allocation !== null && ($allocation->paidMinor !== $payment->paidMinor || $allocation->eligibleMinor !== $payment->eligibleMinor)) {
            return null;
        }

        $touch = $this->attribution->read($scopeReference, $externalReference, $eventType);

        if ($touch === null || ! $touch->verified
            || $touch->scopeReference !== $scopeReference || $touch->externalReference !== $externalReference || $touch->eventType !== $eventType
            || ! in_array($touch->channel, ['pos', 'invoice', 'manual', 'qr'], true)
            || ! $this->reference($touch->evidenceReference) || $touch->evidenceReference === $payment->evidenceReference
            || ($touch->channel === 'qr' && ($touch->customerConfirmationReference === null || $touch->customerConfirmationReference === $payment->evidenceReference))
            || (($touch->engineTouchAt === null) !== ($touch->engineAttributionId === null))
            || ($touch->engineTouchAt !== null && $touch->engineTouchAt > $payment->occurredAt)) {
            return null;
        }

        foreach ([$touch->engineAttributionId, $touch->networkClickId, $touch->redemptionReference, $touch->customerConfirmationReference] as $reference) {
            if ($reference !== null && ! $this->reference($reference)) {
                return null;
            }
        }

        $event = new VerifiedMerchantEvent(
            $payment->provider,
            $payment->providerEventId,
            $scopeReference,
            $externalReference,
            $eventType,
            $payment->eligibleMinor,
            $payment->currency,
            $payment->occurredAt,
            $touch->engineTouchAt,
            $touch->networkClickId,
            $touch->redemptionReference,
            invoiceAllocation: $allocation,
            engineAttributionId: $touch->engineAttributionId,
        );

        try {
            $event->assertAllocation();
        } catch (MerchantEventIdentityConflict) {
            return null;
        }

        return $event;
    }

    private function reference(string $reference): bool
    {
        return $reference !== '' && $reference === mb_trim($reference) && mb_strlen($reference) <= 191
            && preg_match('/[\x00-\x1F\x7F]/', $reference) !== 1;
    }
}
