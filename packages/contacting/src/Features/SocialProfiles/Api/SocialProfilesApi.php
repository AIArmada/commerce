<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Api;

use AIArmada\Contacting\Data\SocialProfileData;

interface SocialProfilesApi
{
    public function socialProfileModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createSocialProfile(string $socialableType, string $socialableId, array $attributes): SocialProfileData;

    /** @param array<string, mixed> $attributes */
    public function updateSocialProfile(string $socialProfileId, array $attributes): SocialProfileData;

    public function deleteSocialProfile(string $socialProfileId): bool;
}
