<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class VerifiedMerchantEvent
{
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public int $revenueMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public ?CarbonImmutable $engineTouchAt,
        public ?string $networkClickId = null,
        public ?string $redemptionReference = null,
        public ?string $localOrderId = null,
        public ?VerifiedInvoiceAllocation $invoiceAllocation = null,
        public ?string $engineAttributionId = null,
    ) {}

    public static function isPaidServiceType(string $eventType): bool
    {
        return in_array($eventType, ['service_paid', 'invoice_line_paid', 'deposit_paid', 'installment_paid', 'milestone_paid'], true);
    }

    public function requiresServiceAuthorization(): bool
    {
        return $this->invoiceAllocation !== null || self::isPaidServiceType($this->eventType);
    }

    public function assertAllocation(): void
    {
        $allocation = $this->invoiceAllocation;

        if ($allocation === null) {
            if (in_array($this->eventType, ['invoice_line_paid', 'deposit_paid', 'installment_paid', 'milestone_paid'], true)) {
                throw new MerchantEventIdentityConflict('Itemized payment events require independently verified invoice allocation.');
            }

            return;
        }

        if ($this->localOrderId !== null || $this->revenueMinor !== $allocation->eligibleMinor
            || $this->scopeReference === '' || $this->scopeReference !== mb_trim($this->scopeReference)
            || preg_match('/^[A-Z]{3}$/D', mb_strtoupper($this->currency)) !== 1) {
            throw new MerchantEventIdentityConflict('Invoice allocation does not match the independently verified merchant event.');
        }
    }

    public function identityKey(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->providerEventId], JSON_THROW_ON_ERROR));
    }

    public function identityTermsHash(): string
    {
        return hash('sha256', json_encode([
            $this->scopeReference,
            $this->localOrderId,
            $this->localOrderId === null ? $this->externalReference : null,
            $this->eventType,
            $this->revenueMinor,
            mb_strtoupper($this->currency),
            $this->occurredAt->utc()->startOfSecond()->toIso8601String(),
            $this->engineTouchAt?->utc()->toISOString(),
            $this->networkClickId,
            $this->redemptionReference,
            $this->invoiceAllocation?->toArray(),
            $this->engineAttributionId,
        ], JSON_THROW_ON_ERROR));
    }
}
