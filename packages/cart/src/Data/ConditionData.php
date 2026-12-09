<?php

declare(strict_types=1);

namespace AIArmada\Cart\Data;

final readonly class ConditionData
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $displayName,
        public bool $isGlobal,
        public ?string $ownerType,
        public string | int | null $ownerId,
    ) {}
}
