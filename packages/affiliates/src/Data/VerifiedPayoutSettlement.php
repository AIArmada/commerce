<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Data;

use Carbon\CarbonImmutable;

final readonly class VerifiedPayoutSettlement
{
    public function __construct(
        public PayoutSettlementSubject $subject,
        public string $outcome,
        public string $provider,
        public string $transactionId,
        public string $reference,
        public CarbonImmutable $confirmedAt,
    ) {}

    public function key(): string
    {
        return hash('sha256', json_encode([$this->provider, $this->transactionId], JSON_THROW_ON_ERROR));
    }

    public function matches(PayoutSettlementSubject $subject, string $outcome, ?string $reference): bool
    {
        return hash_equals($subject->fingerprint(), $this->subject->fingerprint())
            && $outcome === $this->outcome
            && in_array($outcome, ['completed', 'failed', 'cancelled'], true)
            && ($reference === null || $reference === $this->reference)
            && ($subject->externalReference === null || $subject->externalReference === $this->reference)
            && $this->validIdentifier($this->provider, 120)
            && $this->validIdentifier($this->transactionId, 255)
            && $this->validIdentifier($this->reference, 160)
            && $subject->createdAt !== null
            && ! $this->confirmedAt->lt(CarbonImmutable::parse($subject->createdAt))
            && ! $this->confirmedAt->isFuture();
    }

    private function validIdentifier(string $value, int $limit): bool
    {
        return $value !== '' && mb_trim($value) === $value && mb_strlen($value) <= $limit;
    }
}
