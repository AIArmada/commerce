<?php

declare(strict_types=1);

namespace AIArmada\Persons\Data;

use JsonSerializable;

final readonly class TitleIssuerData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $issuer_name,
        public string $issuer_type,
        public ?string $institution_id,
        public ?string $country_id,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'issuer_name' => $this->issuer_name,
            'issuer_type' => $this->issuer_type,
            'institution_id' => $this->institution_id,
            'country_id' => $this->country_id,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
