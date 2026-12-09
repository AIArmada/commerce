<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\LiveCart\Api;

use Carbon\CarbonInterface;

interface AbandonedCartCleanup
{
    /**
     * Enumerate cart owner tuples from explicit global context.
     *
     * @return list<array<string, string|int|null>>
     */
    public function owners(): array;

    public function count(
        bool $useExpired,
        int $days,
        CarbonInterface $now,
        ?string $ownerType,
        string | int | null $ownerId,
        bool $deleteMode,
    ): int;

    public function execute(
        bool $useExpired,
        int $days,
        CarbonInterface $now,
        int $batchSize,
        ?string $ownerType,
        string | int | null $ownerId,
        bool $deleteMode,
    ): int;
}
