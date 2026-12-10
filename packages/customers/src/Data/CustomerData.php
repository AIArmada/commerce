<?php

declare(strict_types=1);

namespace AIArmada\Customers\Data;

use JsonSerializable;

final readonly class CustomerData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $first_name,
        public string $last_name,
        public ?string $company,
        public string $status,
        public bool $accepts_marketing,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'company' => $this->company,
            'status' => $this->status,
            'accepts_marketing' => $this->accepts_marketing,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
