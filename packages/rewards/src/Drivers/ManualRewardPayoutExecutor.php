<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Data\RewardPayoutInstruction;

final class ManualRewardPayoutExecutor implements RewardPayoutExecutor
{
    public function submit(RewardPayoutInstruction $request): RewardPayoutExecution
    {
        return new RewardPayoutExecution(
            status: 'pending',
            externalPayoutId: 'manual:' . (string) $request->operationKey,
            externalReferenceId: null,
            externalProvider: 'manual',
            externalReference: (string) $request->firstReference,
        );
    }

    public function cancel(RewardPayoutInstruction $request): bool
    {
        return true;
    }

    public function status(RewardPayoutInstruction $request): string
    {
        return 'submitted';
    }

    public function settle(RewardPayoutInstruction $request, string $externalStatus, array $context = []): void {}
}
