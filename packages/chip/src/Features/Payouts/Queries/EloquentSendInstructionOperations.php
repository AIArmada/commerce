<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts\Queries;

use AIArmada\Chip\Features\Payouts\Actions\CreateSendInstruction;
use AIArmada\Chip\Features\Payouts\Actions\ResendPayoutWebhook;
use AIArmada\Chip\Features\Payouts\Api\SendInstructionOperations;
use AIArmada\Chip\Features\Payouts\Models\SendInstruction;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

final readonly class EloquentSendInstructionOperations implements SendInstructionOperations
{
    public function __construct(
        private CreateSendInstruction $createSendInstruction,
        private ResendPayoutWebhook $resendPayoutWebhook,
    ) {}

    public function sendInstructionModelClass(): string
    {
        return SendInstruction::class;
    }

    public function createSendInstruction(string $amount, int $bankAccountId, string $description, string $reference, string $email): int
    {
        $instruction = $this->createSendInstruction->handle(
            amount: $amount,
            bankAccountId: $bankAccountId,
            description: $description,
            reference: $reference,
            email: $email,
        );

        return (int) $instruction->getKey();
    }

    public function resendPayoutWebhook(int $instructionId): void
    {
        $this->resendPayoutWebhook->handle($instructionId);
    }

    public function sendInstructionStateLabel(?string $state): string
    {
        $instruction = new SendInstruction;
        $instruction->forceFill(['state' => $state]);

        return $instruction->stateLabel;
    }

    public function sendInstructionStateColor(?string $state): string
    {
        $instruction = new SendInstruction;
        $instruction->forceFill(['state' => $state]);

        return $instruction->stateColor();
    }

    public function sendInstructionAmountInMinorUnits(string $amount): int
    {
        $instruction = new SendInstruction;
        $instruction->forceFill(['amount' => $amount]);

        return $instruction->amountInMinorUnits();
    }

    public function payoutTotalSince(CarbonImmutable $since, string $currency): int
    {
        $totalMajor = SendInstruction::query()
            ->forOwner()
            ->where('state', 'completed')
            ->where('created_at', '>=', $since)
            ->sum('amount');

        $scale = 10 ** MoneyFormatter::precisionFor($currency);

        return BigDecimal::of((string) $totalMajor)->multipliedBy($scale)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    public function payoutSuccessRate(): float
    {
        $counts = SendInstruction::query()->forOwner()
            ->whereIn('state', ['completed', 'rejected', 'deleted'])
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $successful = (int) ($counts['completed'] ?? 0);
        $failed = (int) ($counts['rejected'] ?? 0) + (int) ($counts['deleted'] ?? 0);

        $total = $successful + $failed;

        if ($total === 0) {
            return 100.0;
        }

        return round(($successful / $total) * 100, 1);
    }

    /**
     * @return array<string, float>
     */
    public function dailyPayoutAmounts(CarbonImmutable $startDate, CarbonImmutable $endDate): array
    {
        $daily = SendInstruction::query()
            ->forOwner()
            ->where('state', 'completed')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('DATE(created_at) as day, SUM(amount) as total')
            ->groupBy('day')
            ->pluck('total', 'day')
            ->all();

        $amounts = [];

        foreach ($daily as $day => $total) {
            $amounts[(string) $day] = (float) $total;
        }

        return $amounts;
    }
}
