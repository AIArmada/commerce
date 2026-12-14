<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use InvalidArgumentException;

final readonly class VerifiedInvoiceAllocation
{
    public function __construct(
        public string $invoiceReference,
        public string $lineReference,
        public string $paymentAllocationReference,
        public int $paidMinor,
        public int $eligibleMinor,
        public int $lineEligibleMinor,
    ) {
        foreach ([$invoiceReference, $lineReference, $paymentAllocationReference] as $reference) {
            if ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 255 || str_contains($reference, "\0")) {
                throw new InvalidArgumentException('Invoice allocation requires bounded canonical references.');
            }
        }

        if ($paidMinor <= 0 || $eligibleMinor <= 0 || $lineEligibleMinor <= 0 || $eligibleMinor > $paidMinor || $eligibleMinor > $lineEligibleMinor) {
            throw new InvalidArgumentException('Invoice allocation exceeds its verified paid or eligible basis.');
        }
    }

    public function lineKey(string $scopeReference): string
    {
        return hash('sha256', json_encode([$scopeReference, $this->invoiceReference, $this->lineReference], JSON_THROW_ON_ERROR));
    }

    public function allocationKey(string $scopeReference): string
    {
        return hash('sha256', json_encode([$this->lineKey($scopeReference), $this->paymentAllocationReference], JSON_THROW_ON_ERROR));
    }

    /** @return array{invoice_reference: string, line_reference: string, payment_allocation_reference: string, paid_minor: int, eligible_minor: int, line_eligible_minor: int} */
    public function toArray(): array
    {
        return [
            'invoice_reference' => $this->invoiceReference,
            'line_reference' => $this->lineReference,
            'payment_allocation_reference' => $this->paymentAllocationReference,
            'paid_minor' => $this->paidMinor,
            'eligible_minor' => $this->eligibleMinor,
            'line_eligible_minor' => $this->lineEligibleMinor,
        ];
    }

    /** @param array{invoice_reference: string, line_reference: string, payment_allocation_reference: string, paid_minor: int, eligible_minor: int, line_eligible_minor: int} $allocation */
    public static function fromArray(array $allocation): self
    {
        return new self(
            $allocation['invoice_reference'],
            $allocation['line_reference'],
            $allocation['payment_allocation_reference'],
            $allocation['paid_minor'],
            $allocation['eligible_minor'],
            $allocation['line_eligible_minor'],
        );
    }
}
