<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Data;

use AIArmada\Persons\Enums\AssignmentStatus;
use DateTimeInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class TitleAssignmentData
{
    public function __construct(
        public string $titleId,
        public ?string $id = null,
        public AssignmentStatus $status = AssignmentStatus::Active,
        public DateTimeInterface | string | null $dateAwarded = null,
        public DateTimeInterface | string | null $dateExpired = null,
    ) {
        if (! Str::isUuid($titleId) || ($id !== null && ! Str::isUuid($id))) {
            throw new InvalidArgumentException('Title and assignment identifiers must be valid UUIDs.');
        }
    }

    /** @return array{status: AssignmentStatus, date_awarded: DateTimeInterface | string | null, date_expired: DateTimeInterface | string | null} */
    public function attributes(): array
    {
        return [
            'status' => $this->status,
            'date_awarded' => $this->dateAwarded,
            'date_expired' => $this->dateExpired,
        ];
    }
}
