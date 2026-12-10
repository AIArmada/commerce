<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\Rewards\Enums\RewardEvaluationOutcome;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;

final readonly class RewardEvaluationResult
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public RewardEvaluationOutcome $outcome,
        public RewardAward $award,
        public array $reasons,
        public bool $duplicate = false,
    ) {}
}
