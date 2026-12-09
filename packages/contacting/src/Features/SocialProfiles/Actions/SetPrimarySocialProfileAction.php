<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\SocialProfiles\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use RuntimeException;

final readonly class SetPrimarySocialProfileAction
{
    public function __construct(private SynchronizePrimarySocialProfileAction $synchronize) {}

    public function execute(SocialProfile $profile): SocialProfile
    {
        return $profile->getConnection()->transaction(function () use ($profile): SocialProfile {
            $ownerEnabled = SocialProfile::ownerScopeConfig()->enabled;
            $profile = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(SocialProfile::class, $profile->getKey())
                : SocialProfile::query()->whereKey($profile->getKey())->firstOrFail();

            $parent = $profile->socialable()->lockForUpdate()->firstOrFail();
            $profile = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(SocialProfile::class, $profile->getKey(), lockForUpdate: true)
                : SocialProfile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail();

            if ((string) $profile->socialable_id !== (string) $parent->getKey()
                || $profile->socialable_type !== $parent->getMorphClass()) {
                throw new RuntimeException('The social profile parent changed while locking.');
            }
            $profile->is_primary = true;
            if (! $this->synchronize->execute($profile)) {
                throw new RuntimeException('The contact write was cancelled.');
            }

            return $profile->refresh();
        }, attempts: 3);
    }
}
