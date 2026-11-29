<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Data\DiscountCommitment;

final class CheckoutDiscountCommitmentBuffer
{
    /** @var array<string, array<string, DiscountCommitment>> */
    private array $commitments = [];

    /** @param array<string, DiscountCommitment> $commitments */
    public function remember(string $sessionId, array $commitments): void
    {
        $this->commitments[$sessionId] = $commitments;
    }

    /** @return array<string, DiscountCommitment>|null */
    public function get(string $sessionId): ?array
    {
        return $this->commitments[$sessionId] ?? null;
    }

    public function forget(string $sessionId): void
    {
        unset($this->commitments[$sessionId]);
    }
}
