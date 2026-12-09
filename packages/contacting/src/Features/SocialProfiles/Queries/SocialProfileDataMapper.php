<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Queries;

use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;

final readonly class SocialProfileDataMapper
{
    public function fromSocialProfile(SocialProfile $socialProfile): SocialProfileData
    {
        return new SocialProfileData(
            id: (string) $socialProfile->id,
            platform: $socialProfile->platform,
            purpose: $socialProfile->purpose,
            label: $socialProfile->label,
            handle: $socialProfile->handle,
            url: $socialProfile->url,
            displayName: $socialProfile->display_name,
            externalId: $socialProfile->external_id,
            isPrimary: (bool) $socialProfile->is_primary,
            isPublic: $socialProfile->is_public !== null ? (bool) $socialProfile->is_public : null,
            isVerified: (bool) $socialProfile->is_verified,
            verifiedAt: $socialProfile->verified_at,
            metadata: $socialProfile->metadata ?? [],
            validFrom: $socialProfile->valid_from,
            validUntil: $socialProfile->valid_until,
            sortOrder: $socialProfile->sort_order !== null ? (int) $socialProfile->sort_order : null,
        );
    }
}
