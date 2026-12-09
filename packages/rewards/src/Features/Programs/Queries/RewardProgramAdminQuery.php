<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Programs\Queries;

use AIArmada\Rewards\Features\Programs\Actions\CreateRewardProgramAction;
use AIArmada\Rewards\Features\Programs\Actions\PublishRewardProgramVersionAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramAdminApi;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Carbon\CarbonImmutable;

final readonly class RewardProgramAdminQuery implements RewardProgramAdminApi
{
    public function __construct(
        private CreateRewardProgramAction $createProgram,
        private PublishRewardProgramVersionAction $publishVersion,
        private TransitionRewardProgramStatusAction $transitionStatus,
    ) {}

    public function programModelClass(): string
    {
        return RewardProgram::class;
    }

    public function programTable(): string
    {
        return (new RewardProgram)->getTable();
    }

    public function programMode(string $programId): string
    {
        return RewardProgram::query()->findOrFail($programId)->mode->value;
    }

    public function createProgram(string $familyKey, string $title, string $mode, ?string $ownerType, ?string $ownerId, string $purpose): string
    {
        $program = $this->createProgram->handle($familyKey, $title, $mode, $ownerType, $ownerId, $purpose);

        return (string) $program->getKey();
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $terms
     */
    public function publishVersion(string $programId, CarbonImmutable $effectiveFrom, array $rules, array $terms, ?string $reason, string $publishedByType, string $publishedById): string
    {
        $version = $this->publishVersion->handle($programId, $effectiveFrom, $rules, $terms, $reason, $publishedByType, $publishedById);

        return (string) $version->getKey();
    }

    public function transitionStatus(string $programId, string $to): void
    {
        $this->transitionStatus->handle($programId, $to);
    }
}
