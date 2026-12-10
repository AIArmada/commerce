<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Data\RewardPayoutInstruction;
use InvalidArgumentException;

final class NullRewardPayoutExecutor implements RewardPayoutExecutor
{
    public function submit(RewardPayoutInstruction $request): RewardPayoutExecution
    {
        throw new InvalidArgumentException('Payout execution is disabled: no RewardPayoutExecutor is bound.');
    }

    public function cancel(RewardPayoutInstruction $request): bool
    {
        throw new InvalidArgumentException('Payout execution is disabled: no RewardPayoutExecutor is bound.');
    }

    public function status(RewardPayoutInstruction $request): string
    {
        throw new InvalidArgumentException('Payout execution is disabled: no RewardPayoutExecutor is bound.');
    }

    public function settle(RewardPayoutInstruction $request, string $externalStatus, array $context = []): void
    {
        throw new InvalidArgumentException('Payout execution is disabled: no RewardPayoutExecutor is bound.');
    }
}
