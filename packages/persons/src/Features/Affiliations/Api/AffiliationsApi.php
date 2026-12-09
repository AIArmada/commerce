<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Api;

use AIArmada\Persons\Data\AffiliationData;

interface AffiliationsApi
{
    /** @param array<string, mixed> $attributes */
    public function createAffiliation(string $personId, array $attributes): AffiliationData;

    /** @param array<string, mixed> $attributes */
    public function updateAffiliation(string $personId, string $affiliationId, array $attributes): AffiliationData;

    public function deleteAffiliation(string $personId, string $affiliationId): bool;
}
