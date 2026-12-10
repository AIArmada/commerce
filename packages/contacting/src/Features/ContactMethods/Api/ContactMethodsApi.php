<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Api;

use AIArmada\Contacting\Data\ContactMethodData;

interface ContactMethodsApi
{
    /** @return class-string */
    public function contactMethodModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createContactMethod(string $contactableType, string $contactableId, array $attributes): ContactMethodData;

    /** @param array<string, mixed> $attributes */
    public function updateContactMethod(string $contactMethodId, array $attributes): ContactMethodData;

    public function deleteContactMethod(string $contactMethodId): bool;

    /** @param array<string, string|null> $changes */
    public function replaceGeneralContactMethods(string $contactableType, string $contactableId, array $changes): void;

    public function deleteContactMethodsForEntity(string $contactableType, string $contactableId): void;

    /** @param list<string> $contactableIds */
    public function deleteContactMethodsForEntities(string $contactableType, array $contactableIds): void;

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function validateContactMethodData(ContactMethodData | array $data): ContactMethodData;

    public function moveContactMethod(string $contactMethodId, string $contactableType, string $contactableId): void;
}
