<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Queries;

use AIArmada\Persons\Data\AffiliationData;
use AIArmada\Persons\Features\Affiliations\Actions\SaveAffiliation;
use AIArmada\Persons\Features\Affiliations\Api\AffiliationsApi;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\ModelResolver;

final readonly class EloquentAffiliationsApi implements AffiliationsApi
{
    public function __construct(
        private SaveAffiliation $affiliations,
        private AffiliationDataMapper $mapper,
    ) {}

    public function createAffiliation(string $personId, array $attributes): AffiliationData
    {
        return $this->mapper->fromAffiliation($this->affiliations->create($this->person($personId), $attributes));
    }

    public function updateAffiliation(string $personId, string $affiliationId, array $attributes): AffiliationData
    {
        return $this->mapper->fromAffiliation(
            $this->affiliations->update($this->person($personId), $this->affiliation($affiliationId), $attributes)
        );
    }

    public function deleteAffiliation(string $personId, string $affiliationId): bool
    {
        return $this->affiliations->delete($this->person($personId), $this->affiliation($affiliationId));
    }

    private function affiliation(string $affiliationId): Affiliation
    {
        return Affiliation::query()->findOrFail($affiliationId);
    }

    private function person(string $personId): Person
    {
        $class = ModelResolver::personClass();

        return $class::query()->findOrFail($personId);
    }
}
