<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\Permission\Contracts\PermissionsTeamResolver;

final class OwnerContextTeamResolver implements PermissionsTeamResolver
{
    public function getPermissionsTeamId(): int | string | null
    {
        return OwnerContext::resolve()?->getKey();
    }

    /**
     * @param  int|string|Model|null  $id
     */
    public function setPermissionsTeamId($id): void
    {
        $owner = $this->resolveOwner($id);

        if (OwnerContext::hasActiveRequest()) {
            OwnerContext::setForRequest($owner);

            return;
        }

        OwnerContext::updateActiveOverride($owner);
    }

    private function resolveOwner(int | string | Model | null $id): ?Model
    {
        if ($id instanceof Model || $id === null) {
            return $id;
        }

        $teamType = config('commerce-support.owner.team_type');

        if (! is_string($teamType) || $teamType === '') {
            throw new InvalidArgumentException('commerce-support.owner.team_type must be configured to resolve a team model.');
        }

        return OwnerContext::fromTypeAndId($teamType, $id);
    }
}
