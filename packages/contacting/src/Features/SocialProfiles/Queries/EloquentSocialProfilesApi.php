<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Queries;

use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\SocialProfiles\Actions\CreateSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\DeleteSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\DeleteSocialProfilesForEntityAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\MoveSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\UpdateSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final readonly class EloquentSocialProfilesApi implements SocialProfilesApi
{
    public function __construct(
        private CreateSocialProfileAction $create,
        private UpdateSocialProfileAction $update,
        private DeleteSocialProfileAction $delete,
        private ContactingModelReferenceGuard $references,
        private SocialProfileDataMapper $mapper,
        private DeleteSocialProfilesForEntityAction $deleteForEntity,
        private MoveSocialProfileAction $move,
    ) {}

    /** @return class-string<Model> */
    public function socialProfileModelClass(): string
    {
        return SocialProfile::class;
    }

    public function createSocialProfile(string $socialableType, string $socialableId, array $attributes): SocialProfileData
    {
        $target = $this->references->resolve($socialableType, $socialableId);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('A persisted contact target is required.');
        }

        return $this->mapper->fromSocialProfile($this->create->execute($target, $attributes));
    }

    public function updateSocialProfile(string $socialProfileId, array $attributes): SocialProfileData
    {
        return $this->mapper->fromSocialProfile(
            $this->update->execute($this->socialProfile($socialProfileId), $attributes)
        );
    }

    public function deleteSocialProfile(string $socialProfileId): bool
    {
        return $this->delete->execute($this->socialProfile($socialProfileId));
    }

    public function deleteSocialProfilesForEntity(string $socialableType, string $socialableId): void
    {
        $this->deleteForEntity->execute($this->entityReference($socialableType, $socialableId));
    }

    /** @param list<string> $socialableIds */
    public function deleteSocialProfilesForEntities(string $socialableType, array $socialableIds): void
    {
        $this->deleteForEntity->executeForEntities($socialableType, $socialableIds);
    }

    public function moveSocialProfile(string $socialProfileId, string $socialableType, string $socialableId): void
    {
        $target = $this->references->resolve($socialableType, $socialableId);

        if (! $target instanceof Model) {
            throw new InvalidArgumentException('A persisted contact target is required.');
        }

        $this->move->execute($this->socialProfile($socialProfileId), $target);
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

    private function socialProfile(string $socialProfileId): SocialProfile
    {
        return SocialProfile::query()->findOrFail($socialProfileId);
    }
}
