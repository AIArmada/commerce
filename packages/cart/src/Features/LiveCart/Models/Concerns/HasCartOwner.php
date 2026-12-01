<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\LiveCart\Models\Concerns;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use InvalidArgumentException;

/**
 * Standard owner scoping for cart models.
 *
 * - Uses commerce-support HasOwner columns: owner_type / owner_id
 * - When cart.owner.enabled=true, scopeForOwner() resolves owner via OwnerContext
 * - When enabled and no owner context exists, reads and writes are blocked (fail-fast)
 */
trait HasCartOwner
{
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;

    protected static string $ownerScopeConfigKey = 'cart.owner';

    public static function ownerScopingEnabled(): bool
    {
        return OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled;
    }

    public static function resolveCurrentOwner(): ?EloquentModel
    {
        if (! self::ownerScopingEnabled()) {
            return null;
        }

        /** @var EloquentModel|null $owner */
        $owner = OwnerContext::resolve();

        return $owner;
    }

    public static function hasExplicitGlobalOwnerContext(): bool
    {
        return self::ownerScopingEnabled() && OwnerContext::isExplicitGlobal();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForOwner(Builder $query, EloquentModel | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        if (! self::ownerScopingEnabled()) {
            return $query;
        }

        if ($owner === OwnerContext::CURRENT) {
            $owner = self::resolveCurrentOwner();

            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                static::class . ' requires an owner context or explicit global context.',
            );
        }

        if (is_string($owner)) {
            throw new InvalidArgumentException('Owner must be an Eloquent model, null, or omitted.');
        }

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            static::class . ' requires an owner context or explicit global context.',
        );

        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }
}
