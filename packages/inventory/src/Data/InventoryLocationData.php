<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Data;

final readonly class InventoryLocationData
{
    public function __construct(
        public string $id,
        public string $name,
        public string $code,
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $postcode = null,
        public ?string $country = null,
    ) {}
}
