<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Data;

final readonly class InteractionRemovalResult
{
    public function __construct(
        public ?string $id,
        public bool $removed,
        public bool $wasActive,
    ) {}

    public static function fromRemoval(?RemovedInteractionData $removal): self
    {
        return new self($removal?->id, $removal !== null, $removal !== null && $removal->wasActive);
    }
}
