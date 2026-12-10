<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Queries;

use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Actions\CreateContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\DeleteContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\DeleteContactMethodsForEntityAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\MoveContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\ReplaceGeneralContactMethods;
use AIArmada\Contacting\Features\ContactMethods\Actions\UpdateContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\ValidateContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final readonly class EloquentContactMethodsApi implements ContactMethodsApi
{
    public function __construct(
        private CreateContactMethodAction $create,
        private UpdateContactMethodAction $update,
        private DeleteContactMethodAction $delete,
        private ContactingModelReferenceGuard $references,
        private ContactMethodDataMapper $mapper,
        private ReplaceGeneralContactMethods $replaceGeneral,
        private DeleteContactMethodsForEntityAction $deleteForEntity,
        private ValidateContactMethodData $validate,
        private MoveContactMethodAction $move,
    ) {}

    /** @return class-string<Model> */
    public function contactMethodModelClass(): string
    {
        return ContactMethod::class;
    }

    public function createContactMethod(string $contactableType, string $contactableId, array $attributes): ContactMethodData
    {
        $target = $this->references->resolve($contactableType, $contactableId);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('A persisted contact target is required.');
        }

        return $this->mapper->fromContactMethod($this->create->execute($target, $attributes));
    }

    public function updateContactMethod(string $contactMethodId, array $attributes): ContactMethodData
    {
        return $this->mapper->fromContactMethod(
            $this->update->execute($this->contactMethod($contactMethodId), $attributes)
        );
    }

    public function deleteContactMethod(string $contactMethodId): bool
    {
        return $this->delete->execute($this->contactMethod($contactMethodId));
    }

    /** @param array<string, string|null> $changes */
    public function replaceGeneralContactMethods(string $contactableType, string $contactableId, array $changes): void
    {
        $target = $this->references->resolve($contactableType, $contactableId);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('A persisted contact target is required.');
        }

        $this->replaceGeneral->execute($target, $changes);
    }

    public function deleteContactMethodsForEntity(string $contactableType, string $contactableId): void
    {
        $this->deleteForEntity->execute($this->entityReference($contactableType, $contactableId));
    }

    /** @param list<string> $contactableIds */
    public function deleteContactMethodsForEntities(string $contactableType, array $contactableIds): void
    {
        $this->deleteForEntity->executeForEntities($contactableType, $contactableIds);
    }

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function validateContactMethodData(ContactMethodData | array $data): ContactMethodData
    {
        return $this->validate->execute($data);
    }

    public function moveContactMethod(string $contactMethodId, string $contactableType, string $contactableId): void
    {
        $target = $this->references->resolve($contactableType, $contactableId);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('A persisted contact target is required.');
        }

        $this->move->execute($this->contactMethod($contactMethodId), $target);
    }

    private function entityReference(string $type, string $id): Model
    {
        $modelClass = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            throw new InvalidArgumentException('The model reference type is invalid.');
        }

        $entity = new $modelClass;
        $entity->setAttribute($entity->getKeyName(), $id);

        return $entity;
    }

    private function contactMethod(string $contactMethodId): ContactMethod
    {
        return ContactMethod::query()->findOrFail($contactMethodId);
    }
}
