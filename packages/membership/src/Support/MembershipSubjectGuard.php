<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use Illuminate\Database\Eloquent\Model;

final class MembershipSubjectGuard
{
    public function validate(Model $subject): void
    {
        if (! method_exists($subject::class, 'ownerScopeConfig') && ! method_exists($subject::class, 'scopeForOwner')) {
            return;
        }

        if (method_exists($subject::class, 'ownerScopeConfig')) {
            /** @var callable(): OwnerScopeConfig $resolveOwnerScopeConfig */
            $resolveOwnerScopeConfig = [$subject::class, 'ownerScopeConfig'];
            $config = $resolveOwnerScopeConfig();

            if (! $config->enabled) {
                return;
            }
        }

        OwnerWriteGuard::findOrFailForOwner($subject::class, $subject->getKey());
    }

    public function findInvitationOrFail(string $id, bool $lockForUpdate = false): MembershipInvitation
    {
        if (! MembershipInvitation::ownerScopeConfig()->enabled) {
            $query = MembershipInvitation::query()->whereKey($id);

            if ($lockForUpdate) {
                $query->lockForUpdate();
            }

            return $query->firstOrFail();
        }

        return OwnerWriteGuard::findOrFailForOwner(MembershipInvitation::class, $id, lockForUpdate: $lockForUpdate);
    }

    public function findApplicationOrFail(string $id, bool $lockForUpdate = false): MembershipApplication
    {
        if (! MembershipApplication::ownerScopeConfig()->enabled) {
            $query = MembershipApplication::query()->whereKey($id);

            if ($lockForUpdate) {
                $query->lockForUpdate();
            }

            return $query->firstOrFail();
        }

        return OwnerWriteGuard::findOrFailForOwner(MembershipApplication::class, $id, lockForUpdate: $lockForUpdate);
    }
}
