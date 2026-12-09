<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Credentials\Api;

use AIArmada\Persons\Data\CredentialAssignmentData;
use AIArmada\Persons\Data\CredentialDefinitionData;

interface CredentialsApi
{
    public function credentialDefinitionModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createCredentialDefinition(array $attributes): CredentialDefinitionData;

    /** @param array<string, mixed> $attributes */
    public function updateCredentialDefinition(string $definitionId, array $attributes): CredentialDefinitionData;

    public function deleteCredentialDefinition(string $definitionId): bool;

    /** @param array<string, mixed> $attributes */
    public function assignCredential(string $personId, string $credentialId, array $attributes = []): CredentialAssignmentData;

    /** @param array<string, mixed> $attributes */
    public function updateCredentialAssignment(string $personId, string $assignmentId, array $attributes): CredentialAssignmentData;

    public function deleteCredentialAssignment(string $personId, string $assignmentId): bool;

    public function assertCredentialDefinitionExists(string $definitionId): void;

    public function personHasCredentialAssignment(string $personId, string $credentialId, ?string $excludeAssignmentId = null): bool;
}
