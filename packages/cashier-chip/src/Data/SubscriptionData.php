<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Data;

use Carbon\CarbonImmutable;
use JsonSerializable;

final readonly class SubscriptionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $type,
        public string $chip_status,
        public ?string $chip_price,
        public ?int $quantity,
        public ?CarbonImmutable $trial_ends_at,
        public ?CarbonImmutable $ends_at,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'chip_status' => $this->chip_status,
            'chip_price' => $this->chip_price,
            'quantity' => $this->quantity,
            'trial_ends_at' => $this->trial_ends_at,
            'ends_at' => $this->ends_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
