<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Api;

interface AffiliationSubjectValidator
{
    /** @param list<string> $institutionIds */
    public function assertValid(string $subjectType, string $subjectId, array $institutionIds): void;
}
