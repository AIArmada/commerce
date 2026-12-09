<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps\Api;

interface ResolutionGapAdminApi
{
    public function resolutionGapModelClass(): string;

    /** @return array<string, string> */
    public function roleOptions(?string $ownerType, ?string $ownerId): array;
}
