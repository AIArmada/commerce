<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rules\Unique;
use InvalidArgumentException;

final class OwnerUniqueRule
{
    /**
     * @param  class-string<Model>  $modelClass  An owner-scoped model exposing ::ownerScopeConfig().
     */
    public static function scopeToOwner(Unique $rule, string $modelClass): Unique
    {
        if (! method_exists($modelClass, 'ownerScopeConfig')) {
            throw new InvalidArgumentException(sprintf('Model [%s] does not expose ::ownerScopeConfig().', $modelClass));
        }

        /** @var OwnerScopeConfig $config */
        $config = $modelClass::ownerScopeConfig();

        if (! $config->enabled) {
            return $rule;
        }

        $owner = OwnerContext::resolveConfigured($config);

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', $modelClass),
        );

        $includeGlobal = OwnerScopeOverride::suppressIncludeGlobal() ? false : $config->includeGlobal;
        $typeColumn = $config->ownerTypeColumn;
        $idColumn = $config->ownerIdColumn;

        if ($owner instanceof Model) {
            if ($includeGlobal) {
                return $rule->where(function (Builder $query) use ($owner, $typeColumn, $idColumn): void {
                    $query
                        ->where(function (Builder $ownerQuery) use ($owner, $typeColumn, $idColumn): void {
                            $ownerQuery
                                ->where($typeColumn, $owner->getMorphClass())
                                ->where($idColumn, (string) $owner->getKey());
                        })
                        ->orWhere(function (Builder $globalQuery) use ($typeColumn, $idColumn): void {
                            $globalQuery->whereNull($typeColumn)->whereNull($idColumn);
                        });
                });
            }

            return $rule
                ->where($typeColumn, $owner->getMorphClass())
                ->where($idColumn, (string) $owner->getKey());
        }

        return $rule
            ->whereNull($typeColumn)
            ->whereNull($idColumn);
    }
}
