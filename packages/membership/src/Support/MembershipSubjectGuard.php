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
        return $this->findModelOrFail(MembershipInvitationModel::resolve(), $id, $lockForUpdate);
    }

    public function findApplicationOrFail(string $id, bool $lockForUpdate = false): MembershipApplication
    {
        return $this->findModelOrFail(MembershipApplicationModel::resolve(), $id, $lockForUpdate);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @return TModel
     */
    private function findModelOrFail(string $modelClass, string $id, bool $lockForUpdate): Model
    {
        if (! method_exists($modelClass, 'ownerScopeConfig')) {
            $query = $modelClass::query()->whereKey($id);

            if ($lockForUpdate) {
                $query->lockForUpdate();
            }

            return $query->firstOrFail();
        }

        /** @var callable(): OwnerScopeConfig $resolveOwnerScopeConfig */
        $resolveOwnerScopeConfig = [$modelClass, 'ownerScopeConfig'];
        $config = $resolveOwnerScopeConfig();

        if (! $config->enabled) {
            $query = $modelClass::query()->whereKey($id);

            if ($lockForUpdate) {
                $query->lockForUpdate();
            }

            return $query->firstOrFail();
        }

        /** @var TModel $model */
        $model = OwnerWriteGuard::findOrFailForOwner($modelClass, $id, lockForUpdate: $lockForUpdate);

        return $model;
    }
}
