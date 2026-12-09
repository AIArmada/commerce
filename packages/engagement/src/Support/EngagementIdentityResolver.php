<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Support;

use AIArmada\Engagement\Contracts\CanInteract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final class EngagementIdentityResolver
{
    public static function resolve(string $type, string $id): Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException(sprintf('Engagement identity type [%s] does not resolve to a model.', $type));
        }

        return $class::query()->findOrFail($id);
    }

    /** @return Model&CanInteract */
    public static function actor(string $type, string $id): Model
    {
        $model = self::resolve($type, $id);

        if (! $model instanceof CanInteract) {
            throw new AuthorizationException('The signed-in user cannot perform engagement actions.');
        }

        return $model;
    }

    /**
     * @template TCapability of object
     *
     * @param  class-string<TCapability>  $contract
     * @return Model&TCapability
     */
    public static function subject(string $type, string $id, string $contract): Model
    {
        $model = self::resolve($type, $id);

        if (! $model instanceof $contract) {
            throw new AuthorizationException('The record does not support this engagement action.');
        }

        return $model;
    }

    /**
     * @template TCapability of object
     *
     * @param  class-string<TCapability>  $contract
     * @return Model&TCapability
     */
    public static function requireRelation(mixed $value, string $contract): Model
    {
        if (! $value instanceof Model || ! $value instanceof $contract) {
            throw new AuthorizationException('The record does not support this engagement action.');
        }

        return $value;
    }
}
