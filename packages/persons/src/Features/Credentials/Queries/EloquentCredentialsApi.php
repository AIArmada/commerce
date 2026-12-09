<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Credentials\Queries;

use AIArmada\Persons\Data\CredentialAssignmentData;
use AIArmada\Persons\Data\CredentialDefinitionData;
use AIArmada\Persons\Features\Credentials\Actions\AssignCredentialAction;
use AIArmada\Persons\Features\Credentials\Actions\DeleteCredentialDefinition;
use AIArmada\Persons\Features\Credentials\Actions\SaveCredentialDefinition;
use AIArmada\Persons\Features\Credentials\Api\CredentialsApi;
use AIArmada\Persons\Features\Credentials\Models\CredentialAssignment;
use AIArmada\Persons\Features\Credentials\Models\CredentialDefinition;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\ModelResolver;

final readonly class EloquentCredentialsApi implements CredentialsApi
{
    public function __construct(
        private SaveCredentialDefinition $definitions,
        private DeleteCredentialDefinition $deleteDefinition,
        private AssignCredentialAction $assignments,
        private CredentialDataMapper $mapper,
    ) {}

    public function credentialDefinitionModelClass(): string
    {
        return CredentialDefinition::class;
    }

    public function createCredentialDefinition(array $attributes): CredentialDefinitionData
    {
        return $this->mapper->fromCredentialDefinition($this->definitions->create($attributes));
    }

    public function updateCredentialDefinition(string $definitionId, array $attributes): CredentialDefinitionData
    {
        return $this->mapper->fromCredentialDefinition(
            $this->definitions->update($this->definition($definitionId), $attributes)
        );
    }

    public function deleteCredentialDefinition(string $definitionId): bool
    {
        return $this->deleteDefinition->execute($this->definition($definitionId));
    }

    public function assignCredential(string $personId, string $credentialId, array $attributes = []): CredentialAssignmentData
    {
        return $this->mapper->fromCredentialAssignment(
            $this->assignments->execute($this->person($personId), $credentialId, $attributes)
        );
    }

    public function updateCredentialAssignment(string $personId, string $assignmentId, array $attributes): CredentialAssignmentData
    {
        return $this->mapper->fromCredentialAssignment(
            $this->assignments->update($this->person($personId), $this->assignment($assignmentId), $attributes)
        );
    }

    public function deleteCredentialAssignment(string $personId, string $assignmentId): bool
    {
        return $this->assignments->delete($this->person($personId), $this->assignment($assignmentId));
    }

    public function assertCredentialDefinitionExists(string $definitionId): void
    {
        CredentialDefinition::query()->findOrFail($definitionId);
    }

    public function personHasCredentialAssignment(string $personId, string $credentialId, ?string $excludeAssignmentId = null): bool
    {
        $person = $this->person($personId);

        return CredentialAssignment::query()
            ->where('credentialable_type', $person->getMorphClass())
            ->where('credentialable_id', $person->getKey())
            ->where('credential_id', $credentialId)
            ->when($excludeAssignmentId !== null, static fn ($query) => $query->whereKeyNot($excludeAssignmentId))
            ->exists();
    }

    private function definition(string $definitionId): CredentialDefinition
    {
        return CredentialDefinition::query()->findOrFail($definitionId);
    }

    private function assignment(string $assignmentId): CredentialAssignment
    {
        return CredentialAssignment::query()->findOrFail($assignmentId);
    }

    private function person(string $personId): Person
    {
        $class = ModelResolver::personClass();

        return $class::query()->findOrFail($personId);
    }
}
