<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Queries;

use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Actions\CreateContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\DeleteContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\UpdateContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class EloquentContactMethodsApi implements ContactMethodsApi
{
    public function __construct(
        private CreateContactMethodAction $create,
        private UpdateContactMethodAction $update,
        private DeleteContactMethodAction $delete,
        private ContactingModelReferenceGuard $references,
        private ContactMethodDataMapper $mapper,
    ) {}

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

    private function contactMethod(string $contactMethodId): ContactMethod
    {
        return ContactMethod::query()->findOrFail($contactMethodId);
    }
}
