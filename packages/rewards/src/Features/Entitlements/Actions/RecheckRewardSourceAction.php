<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceCorrectionStatus;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardSourceFraudStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneCycle;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceCoordinator;
use AIArmada\Rewards\Features\Entitlements\Persistence\RewardSourceCoordinatorLock;
use AIArmada\Rewards\Features\Entitlements\Support\RewardSourceJobScope;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final readonly class RecheckRewardSourceAction
{
    public function __construct(
        private string $businessKey,
        private bool $systemEnumeration = false,
    ) {}

    public function handle(
        RewardSourceFactReader $reader,
        TransitionRewardAwardAction $transition,
        InvalidateRewardMilestoneContributionAction $invalidate,
        ?RewardCorrectionKeySource $keys = null,
    ): void {
        RewardSourceJobScope::assertScope($this->systemEnumeration);

        (new RewardSourceCoordinator)->getConnection()->transaction(function () use ($reader, $transition, $invalidate, $keys): void {
            RewardSourceCoordinatorLock::lockSource($this->businessKey, exclusive: true);
            $this->recheck($reader, $transition, $invalidate, $keys);
        }, attempts: 3);
    }

    private function recheck(
        RewardSourceFactReader $reader,
        TransitionRewardAwardAction $transition,
        InvalidateRewardMilestoneContributionAction $invalidate,
        ?RewardCorrectionKeySource $keys,
    ): void {
        $fact = $reader->read($this->businessKey);

        if ($fact instanceof RewardSourceFact) {
            if ($fact->sourceBusinessKey !== $this->businessKey) {
                throw new InvalidArgumentException('Source reader returned a different business key.');
            }

            if ($fact->isValid
                && ! $fact->isCancelled
                && ! $fact->isBot
                && $fact->correctionStatus === RewardSourceCorrectionStatus::Current
                && $fact->fraudStatus !== RewardSourceFraudStatus::Confirmed) {
                return;
            }

            $evidence = [
                'correction_id' => $fact->correctionId,
                'fraud_status' => $fact->fraudStatus->value,
                'correction_status' => $fact->correctionStatus->value,
                'business_key' => $this->businessKey,
                'source_snapshot' => $fact->snapshot(),
            ];
        } else {
            $cause = $keys?->causeFor($this->businessKey);

            if ($cause === null) {
                return;
            }

            $evidence = [
                'correction_reason' => $cause['reason'],
                'business_key' => $this->businessKey,
                'source_correction' => $cause['evidence'],
            ];
        }

        $scoped = OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled && ! $this->systemEnumeration;
        $awards = RewardAward::query()
            ->where('source_business_key', $this->businessKey)
            ->whereIn('status', [
                RewardAwardStatus::Held->value,
                RewardAwardStatus::PendingReview->value,
                RewardAwardStatus::Approved->value,
            ])
            ->when($scoped, fn ($query) => $query->whereIn('program_id', app(RewardProgramLockApi::class)->accessibleProgramIds()))
            ->lazyById();

        foreach ($awards as $award) {
            /** @var RewardAward $award */
            $to = $award->status === RewardAwardStatus::Approved
                ? RewardAwardStatus::Reversed
                : RewardAwardStatus::Rejected;

            try {
                app(RewardProgramLockApi::class)->withProgramOwner((string) $award->program_id, static function () use ($transition, $award, $to, $evidence): void {
                    $transition->handle(
                        $award,
                        $to,
                        'system',
                        null,
                        'system',
                        'source_withdrawn',
                        $evidence,
                    );
                });
            } catch (InvalidArgumentException $exception) {
                if (str_starts_with($exception->getMessage(), 'Invalid award transition')) {
                    continue;
                }

                throw $exception;
            }
        }

        $contributions = RewardMilestoneContribution::query()
            ->where('source_business_key', $this->businessKey)
            ->whereNull('revoked_at')
            ->when($scoped, fn ($query) => $query->whereHas('cycle', fn ($cycle) => $cycle->whereIn('program_id', app(RewardProgramLockApi::class)->accessibleProgramIds())))
            ->with('cycle')
            ->lazyById();

        foreach ($contributions as $contribution) {
            /** @var RewardMilestoneCycle|null $cycle */
            $cycle = $contribution->cycle;
            $programId = $cycle?->program_id;

            if (! is_string($programId) || $programId === '') {
                Log::warning('Reward source recheck skipped an orphaned milestone contribution.', [
                    'contribution_id' => (string) $contribution->getKey(),
                    'business_key' => $this->businessKey,
                ]);

                continue;
            }

            app(RewardProgramLockApi::class)->withProgramOwner(
                $programId,
                static fn () => $invalidate->handle(
                    $contribution,
                    'system',
                    null,
                    'system',
                    'source_withdrawn',
                ),
            );
        }
    }
}
