<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\Affiliates\Data\PayoutRequest;
use AIArmada\Affiliates\Data\PayoutResult;
use AIArmada\Affiliates\Data\PayoutStatusResult;
use DateTimeInterface;

interface PayoutProcessorInterface
{
    /**
     * Process a payout.
     */
    public function process(PayoutRequest $payout): PayoutResult;

    /**
     * Get the current status of a payout from the processor.
     */
    public function getStatus(PayoutRequest $payout): PayoutStatusResult;

    /**
     * Cancel a pending payout.
     */
    public function cancel(PayoutRequest $payout): bool;

    /**
     * Get the estimated arrival time for a payout.
     */
    public function getEstimatedArrival(PayoutRequest $payout): ?DateTimeInterface;

    /**
     * Get the processing fees for a given amount.
     */
    public function getFees(int $amountMinor, string $currency): int;

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, string>
     */
    public function validateDetails(array $details): array;

    /**
     * Get the processor identifier.
     */
    public function getIdentifier(): string;
}
