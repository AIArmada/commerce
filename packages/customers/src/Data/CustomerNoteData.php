<?php

declare(strict_types=1);

namespace AIArmada\Customers\Data;

use JsonSerializable;

final readonly class CustomerNoteData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $customer_id,
        public string $content,
        public bool $is_internal,
        public bool $is_pinned,
        public ?string $created_by,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'content' => $this->content,
            'is_internal' => $this->is_internal,
            'is_pinned' => $this->is_pinned,
            'created_by' => $this->created_by,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
