<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts\Api;

use Carbon\CarbonImmutable;

interface SendInstructionOperations
{
    public function sendInstructionModelClass(): string;

    public function createSendInstruction(string $amount, int $bankAccountId, string $description, string $reference, string $email): int;

    public function resendPayoutWebhook(int $instructionId): void;

    public function sendInstructionStateLabel(?string $state): string;

    public function sendInstructionStateColor(?string $state): string;

    public function sendInstructionAmountInMinorUnits(string $amount): int;

    public function payoutTotalSince(CarbonImmutable $since, string $currency): int;

    public function payoutSuccessRate(): float;

    /** @return array<string, float> */
    public function dailyPayoutAmounts(CarbonImmutable $startDate, CarbonImmutable $endDate): array;
}
