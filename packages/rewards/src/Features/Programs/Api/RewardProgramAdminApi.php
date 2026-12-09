<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Programs\Api;

use Carbon\CarbonImmutable;

interface RewardProgramAdminApi
{
    public function programModelClass(): string;

    public function programTable(): string;

    public function programMode(string $programId): string;

    public function createProgram(string $familyKey, string $title, string $mode, ?string $ownerType, ?string $ownerId, string $purpose): string;

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $terms
     */
    public function publishVersion(string $programId, CarbonImmutable $effectiveFrom, array $rules, array $terms, ?string $reason, string $publishedByType, string $publishedById): string;

    public function transitionStatus(string $programId, string $to): void;
}
