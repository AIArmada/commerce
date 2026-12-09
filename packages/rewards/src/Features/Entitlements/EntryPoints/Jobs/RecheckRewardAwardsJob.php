<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Features\Entitlements\Actions\InvalidateRewardMilestoneContributionAction;
use AIArmada\Rewards\Features\Entitlements\Actions\RecheckRewardSourceAction;
use AIArmada\Rewards\Features\Entitlements\Actions\TransitionRewardAwardAction;
use AIArmada\Rewards\Features\Entitlements\Support\RewardSourceJobScope;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class RecheckRewardAwardsJob implements OwnerScopedJob, ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    private readonly OwnerJobContext $context;

    public function __construct(
        public readonly string $businessKey,
        public readonly bool $systemEnumeration = false,
    ) {
        $this->context = RewardSourceJobScope::capture($this->systemEnumeration);
    }

    public function ownerContext(): OwnerJobContext
    {
        return $this->context;
    }

    public function uniqueId(): string
    {
        return 'reward-recheck:' . $this->businessKey . ':' . RewardSourceJobScope::key($this->context, $this->systemEnumeration);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(
        RewardSourceFactReader $reader,
        TransitionRewardAwardAction $transition,
        InvalidateRewardMilestoneContributionAction $invalidate,
        RewardProgramLockApi $programs,
        ?RewardCorrectionKeySource $keys = null,
    ): void {
        RewardSourceJobScope::run($this->context, function () use ($reader, $transition, $invalidate, $programs, $keys): void {
            (new RecheckRewardSourceAction($programs, $this->businessKey, $this->systemEnumeration))->handle($reader, $transition, $invalidate, $keys);
        });
    }
}
