<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Enums\TemperatureZone;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class LocationTreeService
{
    public function __construct(
        private SaveInventoryLocation $saveInventoryLocation,
    ) {}

    /**
     * @return Collection<int, InventoryLocation>
     */
    public function getTree(): Collection
    {
        $locations = InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query())
            ->orderBy('depth')
            ->orderBy('name')
            ->get();

        return $this->buildTree($locations);
    }

    /**
     * @return Collection<int, InventoryLocation>
     */
    public function getActiveTree(): Collection
    {
        $locations = InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query())
            ->active()
            ->orderBy('depth')
            ->orderBy('name')
            ->get();

        return $this->buildTree($locations);
    }

    /**
     * @return Collection<int, InventoryLocation>
     */
    public function getSubtree(InventoryLocation $root): Collection
    {
        $query = InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query());
        $persistedRoot = (clone $query)->whereKey($root->getKey())->first();

        if ($persistedRoot === null) {
            throw new InvalidArgumentException('Invalid root location for current owner');
        }

        $locations = $query
            ->withinSubtree($persistedRoot)
            ->orderBy('depth')
            ->orderBy('name')
            ->get();

        return $this->buildTree($locations, $persistedRoot->parent_id);
    }

    /**
     * @return array<array{id: string, name: string, code: string, depth: int, is_active: bool, children_count: int}>
     */
    public function getFlatTree(): array
    {
        return InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query())
            ->withCount('children')
            ->orderByRaw('COALESCE(path, CAST(id AS VARCHAR))')
            ->get()
            ->map(fn (InventoryLocation $loc): array => [
                'id' => $loc->id,
                'name' => $loc->name,
                'code' => $loc->code,
                'depth' => $loc->depth,
                'is_active' => $loc->is_active,
                'children_count' => $loc->children_count,
            ])
            ->toArray();
    }

    /**
     * @return array<string, string>
     */
    public function getSelectOptions(): array
    {
        return InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query())
            ->active()
            ->orderByRaw('COALESCE(path, CAST(id AS VARCHAR))')
            ->get()
            ->mapWithKeys(fn (InventoryLocation $loc): array => [
                $loc->id => str_repeat('— ', $loc->depth) . $loc->name . ' (' . $loc->code . ')',
            ])
            ->toArray();
    }

    public function createLocation(
        string $name,
        string $code,
        ?InventoryLocation $parent = null,
        ?TemperatureZone $zone = null,
        bool $isHazmatCertified = false
    ): InventoryLocation {
        return $this->saveInventoryLocation->create([
            'name' => $name,
            'code' => $code,
            'parent_id' => $parent?->id,
            'is_active' => true,
            'temperature_zone' => $zone?->value,
            'is_hazmat_certified' => $isHazmatCertified,
        ]);
    }

    public function moveLocation(InventoryLocation $location, ?InventoryLocation $newParent): InventoryLocation
    {
        return $this->saveInventoryLocation->update($location, ['parent_id' => $newParent?->id]);
    }

    public function rebuildAllPaths(): int
    {
        return DB::transaction(function (): int {
            $query = InventoryLocation::query();

            if (InventoryOwnerScope::isEnabled()) {
                $owner = InventoryOwnerScope::resolveOwner();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
            }

            $locations = $query->orderBy('id')->lockForUpdate()->get();
            $byParent = $locations->groupBy(static fn (InventoryLocation $location): string => $location->parent_id ?? '');
            $visited = [];

            $rebuild = function (?string $parentId, string $parentPath, int $depth) use (&$rebuild, $byParent, &$visited): void {
                foreach ($byParent->get($parentId ?? '', []) as $location) {
                    if (isset($visited[$location->id]) || $depth > InventoryLocation::MAX_HIERARCHY_DEPTH) {
                        throw new InvalidArgumentException('Invalid inventory location hierarchy.');
                    }

                    $visited[$location->id] = true;
                    $path = $parentPath === '' ? $location->id : $parentPath . '/' . $location->id;
                    $location->forceFill(['path' => $path, 'depth' => $depth]);

                    if ($location->isDirty()) {
                        $location->saveQuietly();
                    }

                    $rebuild($location->id, $path, $depth + 1);
                }
            };

            $rebuild(null, '', 0);

            if (count($visited) !== $locations->count()) {
                throw new InvalidArgumentException('Inventory location hierarchy contains unreachable locations.');
            }

            return count($visited);
        }, 3);
    }

    /**
     * @return Collection<int, InventoryLocation>
     */
    public function getLeafLocations(): Collection
    {
        $query = InventoryLocation::leaves()
            ->active()
            ->orderBy('path');

        InventoryOwnerScope::applyToLocationQuery($query);

        return $query->get();
    }

    /**
     * @return Collection<int, InventoryLocation>
     */
    public function getLocationsAtDepth(int $depth): Collection
    {
        $query = InventoryLocation::atDepth($depth)
            ->active()
            ->orderBy('name');

        InventoryOwnerScope::applyToLocationQuery($query);

        return $query->get();
    }

    public function getMaxDepth(): int
    {
        return (int) InventoryOwnerScope::applyToLocationQuery(InventoryLocation::query())->max('depth');
    }

    /**
     * @return array{valid: bool, reason: string|null}
     */
    public function validateMove(InventoryLocation $location, ?InventoryLocation $newParent): array
    {
        if ($newParent === null) {
            return ['valid' => true, 'reason' => null];
        }

        if ($location->id === $newParent->id) {
            return ['valid' => false, 'reason' => 'Cannot move a location to itself'];
        }

        if ($location->isAncestorOf($newParent)) {
            return ['valid' => false, 'reason' => 'Cannot move a location to its own descendant'];
        }

        if ($location->temperature_zone !== null && $newParent->temperature_zone !== null) {
            $locationZone = TemperatureZone::from($location->temperature_zone);
            $parentZone = TemperatureZone::from($newParent->temperature_zone);

            if (! $locationZone->isCompatibleWith($parentZone)) {
                return [
                    'valid' => false,
                    'reason' => sprintf(
                        'Temperature zone mismatch: %s cannot be placed within %s',
                        $locationZone->label(),
                        $parentZone->label()
                    ),
                ];
            }
        }

        return ['valid' => true, 'reason' => null];
    }

    public function initializeRootPath(InventoryLocation $location): void
    {
        $location->forceFill(['path' => $location->getKey(), 'depth' => 0])->saveQuietly();
    }

    public function assertSubtreeDepth(InventoryLocation $location): void
    {
        $previousPath = $location->getOriginal('path');

        if (! is_string($previousPath) || $previousPath === '') {
            return;
        }

        $deepest = InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->where('path', 'like', $previousPath . '/%')
            ->max('depth');

        if ($deepest !== null && (int) $deepest + $location->depth - (int) $location->getOriginal('depth') > InventoryLocation::MAX_HIERARCHY_DEPTH) {
            throw new InvalidArgumentException('Location subtree exceeds the maximum supported depth.');
        }
    }

    public function reparentChildren(InventoryLocation $location): void
    {
        InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->where('parent_id', $location->getKey())
            ->chunkById(200, function ($children) use ($location): void {
                foreach ($children as $child) {
                    $child->update(['parent_id' => $location->parent_id]);
                }
            });
    }

    public function rebuildDescendantPaths(InventoryLocation $location, string $previousPath, int $previousDepth): void
    {
        if ($location->path === null || $previousPath === '') {
            return;
        }

        $newPrefix = $location->path . '/';
        $oldPrefix = $previousPath . '/';
        $depthDelta = $location->depth - $previousDepth;

        InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->whereKeyNot($location->getKey())
            ->where('path', 'like', $oldPrefix . '%')
            ->chunkById(200, function ($descendants) use ($newPrefix, $oldPrefix, $depthDelta): void {
                foreach ($descendants as $descendant) {
                    $suffix = mb_substr((string) $descendant->path, mb_strlen($oldPrefix));

                    if ($suffix === '') {
                        continue;
                    }

                    $descendant->forceFill([
                        'path' => $newPrefix . $suffix,
                        'depth' => max(0, $descendant->depth + $depthDelta),
                    ])->saveQuietly();
                }
            });
    }

    /**
     * @param  Collection<int, InventoryLocation>  $locations
     * @return Collection<int, InventoryLocation>
     */
    private function buildTree(Collection $locations, ?string $parentId = null): Collection
    {
        $byParent = $locations->groupBy(static fn (InventoryLocation $location): string => $location->parent_id ?? '');
        $visited = [];

        $build = function (?string $parentId) use (&$build, $byParent, &$visited): Collection {
            $tree = new Collection;

            foreach ($byParent->get($parentId ?? '', []) as $location) {
                if (isset($visited[$location->id])) {
                    continue;
                }

                $visited[$location->id] = true;
                $location->setRelation('children', $build($location->id));
                $tree->push($location);
            }

            return $tree;
        };

        return $build($parentId);
    }
}
