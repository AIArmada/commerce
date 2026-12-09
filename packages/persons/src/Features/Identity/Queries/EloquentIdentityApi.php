<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity\Queries;

use AIArmada\Persons\Data\PersonData;
use AIArmada\Persons\Data\PersonNameData;
use AIArmada\Persons\Features\Identity\Actions\CreatePersonAction;
use AIArmada\Persons\Features\Identity\Actions\DeletePersonAction;
use AIArmada\Persons\Features\Identity\Actions\ReorderFeaturedPersonsAction;
use AIArmada\Persons\Features\Identity\Actions\SavePersonName;
use AIArmada\Persons\Features\Identity\Actions\UpdatePersonAction;
use AIArmada\Persons\Features\Identity\Api\IdentityApi;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\ModelResolver;

final readonly class EloquentIdentityApi implements IdentityApi
{
    public function __construct(
        private CreatePersonAction $createPerson,
        private UpdatePersonAction $updatePerson,
        private DeletePersonAction $deletePerson,
        private ReorderFeaturedPersonsAction $reorderFeaturedPersons,
        private SavePersonName $savePersonName,
        private PersonDataMapper $mapper,
    ) {}

    public function createPerson(array $attributes): PersonData
    {
        return $this->mapper->fromPerson($this->createPerson->execute($attributes));
    }

    public function updatePerson(string $personId, array $attributes): PersonData
    {
        return $this->mapper->fromPerson(
            $this->updatePerson->execute($this->person($personId), $attributes)
        );
    }

    public function deletePerson(string $personId): bool
    {
        return $this->deletePerson->execute($this->person($personId));
    }

    public function reorderFeaturedPersons(array $order): void
    {
        $this->reorderFeaturedPersons->handle(ModelResolver::personClass(), $order);
    }

    public function createPersonName(string $personId, array $attributes): PersonNameData
    {
        return $this->mapper->fromPersonName(
            $this->savePersonName->create($this->person($personId), $attributes)
        );
    }

    public function updatePersonName(string $personId, string $nameId, array $attributes): PersonNameData
    {
        return $this->mapper->fromPersonName(
            $this->savePersonName->update($this->person($personId), $this->personName($nameId), $attributes)
        );
    }

    public function deletePersonName(string $personId, string $nameId): bool
    {
        return $this->savePersonName->delete($this->person($personId), $this->personName($nameId));
    }

    private function person(string $personId): Person
    {
        $class = ModelResolver::personClass();

        return $class::query()->findOrFail($personId);
    }

    private function personName(string $nameId): PersonName
    {
        return PersonName::query()->findOrFail($nameId);
    }
}
