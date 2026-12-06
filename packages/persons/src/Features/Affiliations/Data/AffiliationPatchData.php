<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Data;

use AIArmada\Persons\Enums\AffiliationType;
use DateTimeInterface;
use InvalidArgumentException;

final readonly class AffiliationPatchData
{
    public function __construct(
        public ?AffiliationType $type = null,
        public ?string $position = null,
        public DateTimeInterface | string | null $joinedAt = null,
        public DateTimeInterface | string | null $leftAt = null,
        public ?bool $isPrimary = null,
        public bool $clearPosition = false,
        public bool $clearJoinedAt = false,
        public bool $clearLeftAt = false,
    ) {
        if ($position !== null && mb_strlen($position) > 50) {
            throw new InvalidArgumentException('The affiliation position must not exceed 50 characters.');
        }

        if (($clearPosition && $position !== null) || ($clearJoinedAt && $joinedAt !== null) || ($clearLeftAt && $leftAt !== null)) {
            throw new InvalidArgumentException('An affiliation field cannot be set and cleared together.');
        }
    }

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        $attributes = array_filter([
            'affiliation_type' => $this->type,
            'position' => $this->position,
            'joined_at' => $this->joinedAt,
            'left_at' => $this->leftAt,
            'is_primary' => $this->isPrimary,
        ], static fn (mixed $value): bool => $value !== null);

        if ($this->clearPosition) {
            $attributes['position'] = null;
        }

        if ($this->clearJoinedAt) {
            $attributes['joined_at'] = null;
        }

        if ($this->clearLeftAt) {
            $attributes['left_at'] = null;
        }

        return $attributes;
    }
}
