<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Returns\Api;

use JsonSerializable;

final readonly class PackageReturnItemData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $name,
        public int $quantityApproved,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'quantityApproved' => $this->quantityApproved,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
