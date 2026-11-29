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

    public function findInvitationOrFail(string $id): MembershipInvitation
    {
        return $this->findModelOrFail(MembershipInvitation::class, $id);
    }

    public function findApplicationOrFail(string $id): MembershipApplication
    {
        return $this->findModelOrFail(MembershipApplication::class, $id);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    private function findModelOrFail(string $modelClass, string $id): Model
    {
        if (! method_exists($modelClass, 'ownerScopeConfig')) {
            return $modelClass::query()->whereKey($id)->firstOrFail();
        }

        /** @var callable(): OwnerScopeConfig $resolveOwnerScopeConfig */
        $resolveOwnerScopeConfig = [$modelClass, 'ownerScopeConfig'];
        $config = $resolveOwnerScopeConfig();

        if (! $config->enabled) {
            return $modelClass::query()->whereKey($id)->firstOrFail();
        }

        /** @var TModel $model */
        $model = OwnerWriteGuard::findOrFailForOwner($modelClass, $id);

        return $model;
    }
}
