<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity\Data;

use AIArmada\Persons\Enums\PersonNameType;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class PersonNameData
{
    public ?string $id;

    public function __construct(
        ?string $id = null,
        public ?PersonNameType $nameType = null,
        public ?string $fullName = null,
        public ?string $languageCode = null,
        public ?bool $isPrimary = null,
    ) {
        if ($id !== null && ! Str::isUuid($id)) {
            throw new InvalidArgumentException('A valid person name identifier is required.');
        }

        if ($fullName !== null && (mb_trim($fullName) === '' || mb_strlen(mb_trim($fullName)) > 255)) {
            throw new InvalidArgumentException('The name must contain between 1 and 255 characters.');
        }

        if ($languageCode !== null && (mb_trim($languageCode) === '' || mb_strlen(mb_trim($languageCode)) > 10)) {
            throw new InvalidArgumentException('The language code must contain between 1 and 10 characters.');
        }

        $this->id = $id === null ? null : mb_strtolower($id);
    }

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return array_filter([
            'name_type' => $this->nameType,
            'full_name' => $this->fullName,
            'language_code' => $this->languageCode,
            'is_primary' => $this->isPrimary,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
