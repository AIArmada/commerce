<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity\Api;

use AIArmada\Persons\Data\PersonData;
use AIArmada\Persons\Data\PersonNameData;

interface IdentityApi
{
    /** @param array<string, mixed> $attributes */
    public function createPerson(array $attributes): PersonData;

    /** @param array<string, mixed> $attributes */
    public function updatePerson(string $personId, array $attributes): PersonData;

    public function deletePerson(string $personId): bool;

    /** @param list<string> $order */
    public function reorderFeaturedPersons(array $order): void;

    /** @param array<string, mixed> $attributes */
    public function createPersonName(string $personId, array $attributes): PersonNameData;

    /** @param array<string, mixed> $attributes */
    public function updatePersonName(string $personId, string $nameId, array $attributes): PersonNameData;

    public function deletePersonName(string $personId, string $nameId): bool;
}
