<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Tests\Ledgers\Support;

use AIArmada\Rewards\Contracts\RewardPayoutExecution;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Data\RewardPayoutInstruction;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;

/**
 * Test executor that records the durable request status at each adapter call.
 */
final class InspectingPayoutExecutor implements RewardPayoutExecutor
{
    /** @var list<RewardPayoutInstruction> */
    public array $submitted = [];

    /** @var list<string|null> */
    public array $cancelStatuses = [];

    /** @var list<string> */
    public array $settled = [];

    /** @var list<RewardPayoutInstruction> */
    public array $settledInstructions = [];

    /** @var list<RewardPayoutExecution> */
    private array $executions;

    /**
     * @param  list<RewardPayoutExecution>  $executions
     */
    public function __construct(
        array $executions = [],
        private bool $cancelConfirmed = true,
        private string $providerStatus = 'unknown',
    ) {
        $this->executions = $executions;
    }

    public function submit(RewardPayoutInstruction $request): RewardPayoutExecution
    {
        $this->submitted[] = $request;

        return array_shift($this->executions) ?? new RewardPayoutExecution(
            status: 'pending',
            externalPayoutId: 'op:' . $request->operationKey,
            externalProvider: 'inspecting',
            externalReference: $request->firstReference,
        );
    }

    public function cancel(RewardPayoutInstruction $request): bool
    {
        $this->cancelStatuses[] = RewardPayoutRequest::query()
            ->whereKey($request->id)
            ->first()
            ?->status?->value;

        return $this->cancelConfirmed;
    }

    public function status(RewardPayoutInstruction $request): string
    {
        return $this->providerStatus;
    }

    public function settle(RewardPayoutInstruction $request, string $externalStatus, array $context = []): void
    {
        $this->settled[] = $request->id . ':' . $externalStatus;
        $this->settledInstructions[] = $request;
    }
}
