<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class ReactionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $reactor_type,
        public string $reactor_id,
        public string $reactable_type,
        public string $reactable_id,
        public string $reaction_type,
        public string $status,
        public ?string $source,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'reactor_type' => $this->reactor_type,
            'reactor_id' => $this->reactor_id,
            'reactable_type' => $this->reactable_type,
            'reactable_id' => $this->reactable_id,
            'reaction_type' => $this->reaction_type,
            'status' => $this->status,
            'source' => $this->source,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
