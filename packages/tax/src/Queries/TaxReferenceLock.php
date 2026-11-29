<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class TaxReferenceLock
{
    /**
     * @param  list<int|string|null>  $zoneIds
     */
    public static function lockZones(array $zoneIds): void
    {
        $ids = self::normalizeIds($zoneIds);

        foreach ($ids as $id) {
            $zone = TaxOwnerScope::apply(TaxZone::query(), [])
                ->whereKey($id)
                ->select('id')
                ->sharedLock()
                ->first();

            if ($zone === null) {
                throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
            }
        }
    }

    /**
     * @param  list<string|null>  $slugs
     */
    public static function lockClasses(array $slugs): void
    {
        $normalized = [];

        foreach ($slugs as $slug) {
            if (! is_string($slug)) {
                continue;
            }

            $slug = mb_trim($slug);

            if ($slug === '' || TaxClass::isReservedSlug($slug)) {
                continue;
            }

            $normalized[$slug] = $slug;
        }

        ksort($normalized, SORT_STRING);

        foreach ($normalized as $slug) {
            $class = TaxOwnerScope::apply(TaxClass::query(), [])
                ->where('slug', $slug)
                ->select('id')
                ->sharedLock()
                ->first();

            if ($class === null) {
                throw ValidationException::withMessages([
                    'tax_class' => 'The selected tax class does not exist in the current owner scope.',
                ]);
            }
        }
    }

    /**
     * @return Collection<int, TaxClass>
     */
    public static function lockAllClassesForDeletion(?string $ownerType, ?string $ownerId): Collection
    {
        $base = TaxClass::query()->withoutOwnerScope();

        if ($ownerType === null && $ownerId === null) {
            $base->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $base->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        }

        $slugs = $base->orderBy('slug')->pluck('slug')->all();
        $classes = new Collection;

        foreach ($slugs as $slug) {
            $class = (clone $base)
                ->where('slug', $slug)
                ->lockForUpdate()
                ->first();

            if ($class instanceof TaxClass) {
                $classes->push($class);
            }
        }

        return $classes;
    }

    /**
     * @param  list<int|string|null>  $ids
     * @return list<string>
     */
    private static function normalizeIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && $id !== '')) {
                $normalized[(string) $id] = (string) $id;
            }
        }

        ksort($normalized, SORT_STRING);

        return array_values($normalized);
    }
}
