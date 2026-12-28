<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TaxReferenceLock
{
    /**
     * @param  list<int|string|null>  $zoneIds
     */
    public static function lockZones(array $zoneIds, ?string $connection = null): void
    {
        $ids = self::normalizeIds($zoneIds);

        if ($ids === []) {
            return;
        }

        $query = TaxOwnerScope::apply(self::queryFor(new TaxZone, $connection), []);
        $keyName = $query->getModel()->getQualifiedKeyName();

        $locked = $query
            ->whereKey($ids)
            ->orderBy($keyName)
            ->sharedLock()
            ->get([$keyName])
            ->map(static fn (TaxZone $zone): string => (string) $zone->getKey())
            ->all();

        if (array_diff($ids, $locked) !== []) {
            throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
        }
    }

    /**
     * @param  list<string|null>  $slugs
     */
    public static function lockClasses(array $slugs, ?string $connection = null): void
    {
        $normalized = self::normalizeSlugs($slugs);

        if ($normalized === []) {
            return;
        }

        $query = TaxOwnerScope::apply(self::queryFor(new TaxClass, $connection), []);

        $found = $query
            ->whereIn('slug', $normalized)
            ->orderByDesc('is_default')
            ->orderBy('position')
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'slug'])
            ->pluck('slug')
            ->map(static fn (mixed $slug): string => (string) $slug)
            ->all();

        foreach ($normalized as $slug) {
            if (TaxClass::isReservedSlug($slug)) {
                continue;
            }

            if (! in_array($slug, $found, true)) {
                throw ValidationException::withMessages([
                    'tax_class' => 'The selected tax class does not exist in the current owner scope.',
                ]);
            }
        }
    }

    /**
     * @return Collection<int, TaxClass>
     */
    public static function lockClassesForDeletion(
        ?string $ownerType,
        ?string $ownerId,
        ?string $connection = null,
    ): Collection {
        $config = OwnerScopeConfigFactory::forModelClass(TaxClass::class);
        $query = self::queryFor(new TaxClass, $connection)->withoutOwnerScope();

        if ($config->enabled) {
            if ($ownerType === null && $ownerId === null) {
                $query->whereNull($config->ownerTypeColumn)->whereNull($config->ownerIdColumn);
            } else {
                $query->where($config->ownerTypeColumn, $ownerType)->where($config->ownerIdColumn, $ownerId);
            }
        }

        return $query
            ->orderByDesc('is_default')
            ->orderBy('position')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return Builder<TModel>
     */
    private static function queryFor(Model $model, ?string $connection): Builder
    {
        if ($connection !== null) {
            $model->setConnection($connection);
        }

        return $model->newQuery();
    }

    /**
     * @param  list<int|string|null>  $ids
     * @return list<string>
     */
    private static function normalizeIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            if ($id === null) {
                continue;
            }

            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
            }

            $id = mb_strtolower($id);
            $normalized[$id] = $id;
        }

        return array_values($normalized);
    }

    /**
     * @param  list<string|null>  $slugs
     * @return list<string>
     */
    private static function normalizeSlugs(array $slugs): array
    {
        $normalized = [];

        foreach ($slugs as $slug) {
            if (! is_string($slug)) {
                continue;
            }

            $slug = mb_trim($slug);

            if ($slug === '') {
                continue;
            }

            $normalized[$slug] = $slug;
        }

        return array_values($normalized);
    }
}
