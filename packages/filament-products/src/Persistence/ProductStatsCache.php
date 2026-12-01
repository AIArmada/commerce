<?php

declare(strict_types=1);

namespace AIArmada\FilamentProducts\Persistence;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Closure;
use Illuminate\Database\Eloquent\Model;

final class ProductStatsCache
{
    public const string KEY = 'filament-products.stats';

    /**
     * @param  Closure(): array<string, int|float>  $load
     * @return array<string, int|float>
     */
    public static function remember(?Model $owner, Closure $load): array
    {
        $key = OwnerScopeConfigFactory::fromConfig('products.owner')->includeGlobal
            ? self::KEY . '.include-global'
            : self::KEY;

        return OwnerCache::remember($owner, $key, 60, $load);
    }

    public static function forgetFor(Model $model): void
    {
        $owner = method_exists($model, 'getOwner')
            ? $model->getOwner()
            : OwnerContext::resolve();

        OwnerCache::forget($owner, self::KEY);
        OwnerCache::forget($owner, self::KEY . '.include-global');
    }
}
