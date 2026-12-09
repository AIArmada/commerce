<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Queries;

use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\SocialProfiles\Actions\CreateSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\DeleteSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\UpdateSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class EloquentSocialProfilesApi implements SocialProfilesApi
{
    public function __construct(
        private CreateSocialProfileAction $create,
        private UpdateSocialProfileAction $update,
        private DeleteSocialProfileAction $delete,
        private ContactingModelReferenceGuard $references,
        private SocialProfileDataMapper $mapper,
    ) {}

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

    private function socialProfile(string $socialProfileId): SocialProfile
    {
        return SocialProfile::query()->findOrFail($socialProfileId);
    }
}
