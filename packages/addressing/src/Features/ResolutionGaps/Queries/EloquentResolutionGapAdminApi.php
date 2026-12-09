<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ResolutionGaps\Queries;

use AIArmada\Addressing\Features\ResolutionGaps\Api\ResolutionGapAdminApi;
use AIArmada\Addressing\Features\ResolutionGaps\Models\ResolutionGap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final readonly class EloquentResolutionGapAdminApi implements ResolutionGapAdminApi
{
    public function resolutionGapModelClass(): string
    {
        return ResolutionGap::class;
    }

    public function roleOptions(?string $ownerType, ?string $ownerId): array
    {
        return ResolutionGap::query()
            ->forOwner($this->ownerModel($ownerType, $ownerId), true)
            ->distinct()
            ->orderBy('role')
            ->pluck('role', 'role')
            ->mapWithKeys(static fn (string $role): array => [$role => str_replace('_', ' ', ucfirst($role))])
            ->all();
    }

    private function ownerModel(?string $ownerType, ?string $ownerId): ?Model
    {
        if ($ownerType === null || $ownerId === null) {
            return null;
        }

        $ownerClass = Relation::getMorphedModel($ownerType) ?? $ownerType;

        if (! class_exists($ownerClass) || ! is_a($ownerClass, Model::class, true)) {
            return null;
        }

        $owner = new $ownerClass;
        $owner->setAttribute($owner->getKeyName(), $ownerId);

        return $owner;
    }
}
