<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Data;

use AIArmada\Persons\Enums\AffiliationType;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class InstitutionAffiliationData
{
    public string $institutionId;

    public function __construct(
        string $institutionId,
        public AffiliationType $newType,
        public ?string $position,
        public bool $isPrimary,
    ) {
        if (! Str::isUuid($institutionId)) {
            throw new InvalidArgumentException('A valid institution identifier is required.');
        }

        if ($position !== null && mb_strlen($position) > 50) {
            throw new InvalidArgumentException('The affiliation position must not exceed 50 characters.');
        }

        $this->institutionId = mb_strtolower($institutionId);
    }
}
