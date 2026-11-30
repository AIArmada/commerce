<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Queries;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionClass;

final readonly class OwnerScopedPricingReference
{
    public static function assertAccessible(
        ?string $type,
        int | string | null $id,
        ?string $ownerType,
        int | string | null $ownerId,
        string $label,
        bool $allowMissingClass = false,
    ): void {
        if (! (bool) config('pricing.features.owner.enabled', false)) {
            return;
        }

        if ($type === null || mb_trim($type) === '') {
            throw new AuthorizationException("{$label} does not reference a valid model type.");
        }

        $type = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($type)) {
            if ($allowMissingClass) {
                return;
            }

            throw new AuthorizationException("{$label} references an unresolved model type.");
        }

        if (! is_a($type, Model::class, true)) {
            throw new AuthorizationException("{$label} does not reference an Eloquent model.");
        }

        if ((new ReflectionClass($type))->isAbstract()) {
            throw new AuthorizationException("{$label} references an abstract model.");
        }

        if (! in_array(HasOwner::class, class_uses_recursive($type), true)) {
            return;
        }

        /** @var Model $model */
        $model = new $type;

        $config = method_exists($type, 'ownerScopeConfig') && is_callable([$type, 'ownerScopeConfig'])
            ? call_user_func([$type, 'ownerScopeConfig'])
            : null;

        if (! $config instanceof OwnerScopeConfig) {
            $config = new OwnerScopeConfig(
                enabled: true,
                includeGlobal: false,
                owner: null,
                ownerTypeColumn: 'owner_type',
                ownerIdColumn: 'owner_id',
            );
        }

        if ($id === null || (is_string($id) && mb_trim($id) === '')) {
            throw new AuthorizationException("{$label} does not reference a persisted record.");
        }

        $query = $type::query()->withoutGlobalScope(OwnerScope::class)->whereKey($id);
        $ownerTypeColumn = $model->qualifyColumn($config->ownerTypeColumn);
        $ownerIdColumn = $model->qualifyColumn($config->ownerIdColumn);
        $includeGlobal = (bool) config('pricing.features.owner.include_global', false);

        $query->where(function (Builder $scope) use ($ownerType, $ownerId, $ownerTypeColumn, $ownerIdColumn, $includeGlobal): void {
            if ($ownerType === null || $ownerId === null) {
                $scope->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);

                return;
            }

            $scope->where(function (Builder $owned) use ($ownerType, $ownerId, $ownerTypeColumn, $ownerIdColumn): void {
                $owned->where($ownerTypeColumn, $ownerType)->where($ownerIdColumn, $ownerId);
            });

            if ($includeGlobal) {
                $scope->orWhere(function (Builder $global) use ($ownerTypeColumn, $ownerIdColumn): void {
                    $global->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);
                });
            }
        });

        if (! $query->exists()) {
            throw new AuthorizationException("{$label} is not accessible in the current owner scope.");
        }
    }
}
