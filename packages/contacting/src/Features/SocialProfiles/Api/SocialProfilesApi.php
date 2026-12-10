<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Api;

use AIArmada\Contacting\Data\SocialProfileData;

interface SocialProfilesApi
{
    /** @return class-string */
    public function socialProfileModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createSocialProfile(string $socialableType, string $socialableId, array $attributes): SocialProfileData;

    /** @param array<string, mixed> $attributes */
    public function updateSocialProfile(string $socialProfileId, array $attributes): SocialProfileData;

    public function deleteSocialProfile(string $socialProfileId): bool;

    public function deleteSocialProfilesForEntity(string $socialableType, string $socialableId): void;

    /** @param list<string> $socialableIds */
    public function deleteSocialProfilesForEntities(string $socialableType, array $socialableIds): void;

    public function moveSocialProfile(string $socialProfileId, string $socialableType, string $socialableId): void;
}
