<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Data;

final readonly class RemovedInteractionData
{
    public function __construct(
        public string $id,
        public bool $wasActive,
    ) {}
}
