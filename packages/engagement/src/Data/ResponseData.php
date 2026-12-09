<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Data;

use JsonSerializable;

final readonly class ResponseData implements JsonSerializable
{
    /** @param array<string, mixed>|null $metadata */
    public function __construct(
        public string $id,
        public string $responder_type,
        public string $responder_id,
        public string $respondable_type,
        public string $respondable_id,
        public string $response_type,
        public string $status,
        public string $visibility,
        public ?string $source,
        public ?array $metadata,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'responder_type' => $this->responder_type,
            'responder_id' => $this->responder_id,
            'respondable_type' => $this->respondable_type,
            'respondable_id' => $this->respondable_id,
            'response_type' => $this->response_type,
            'status' => $this->status,
            'visibility' => $this->visibility,
            'source' => $this->source,
            'metadata' => $this->metadata,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
