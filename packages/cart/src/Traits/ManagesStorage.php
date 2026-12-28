<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Exceptions\CartConflictException;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Cart\Storage\CartStorageSnapshot;
use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Closure;
use Exception;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;

trait ManagesStorage
{
    /**
     * Maximum number of times a domain mutation is recomputed against fresh
     * content after losing a revision race before the conflict is surfaced.
     */
    private const MAX_MUTATION_ATTEMPTS = 3;

    /**
     * Per-cart resolved associated models, keyed by "class:id".
     *
     * The Cart object is request-scoped, so this cache never leaks across requests.
     *
     * @var array<string, object|string|null>
     */
    private array $associatedModelCache = [];

    /**
     * Get all cart items (with dynamic condition evaluation)
     */
    public function getItems(): CartCollection
    {
        $this->evaluateDynamicConditionsIfDirty();

        return $this->getItemsFromStorage();
    }

    /**
     * Get items directly from storage (no dynamic condition evaluation)
     *
     * Used internally to avoid infinite recursion when evaluating
     * dynamic conditions that need access to item data.
     */
    protected function getItemsFromStorage(): CartCollection
    {
        return $this->hydrateItems($this->storage->getItems($this->getIdentifier(), $this->instance()));
    }

    /**
     * Read the complete cart content together with the revision it was read at.
     */
    public function storageSnapshot(): ?CartStorageSnapshot
    {
        return $this->storage->getSnapshot($this->getIdentifier(), $this->instance());
    }

    /**
     * Hydrate items from one coherent storage snapshot without another live read.
     */
    public function itemsFromStorageSnapshot(CartStorageSnapshot $snapshot): CartCollection
    {
        return $this->hydrateItems($snapshot->items);
    }

    /**
     * Hydrate conditions from one coherent storage snapshot without another live read.
     */
    public function conditionsFromStorageSnapshot(CartStorageSnapshot $snapshot): CartConditionCollection
    {
        return $this->hydrateConditions($snapshot->conditions);
    }

    /**
     * Hydrate raw stored item data into a cart collection.
     *
     * @param  array<string, mixed>  $items
     */
    private function hydrateItems(array $items): CartCollection
    {
        $this->warmAssociatedModelCache($items);

        $collection = new CartCollection;
        foreach ($items as $itemData) {
            if (is_array($itemData) && isset($itemData['id'])) {
                $associatedModel = null;
                if (isset($itemData['associated_model'])) {
                    $associatedModel = $this->restoreAssociatedModel($itemData['associated_model']);
                }

                $item = new CartItem(
                    $itemData['id'],
                    $itemData['name'],
                    (int) $itemData['price'],
                    $itemData['quantity'],
                    $itemData['attributes'] ?? [],
                    $itemData['conditions'] ?? [],
                    $associatedModel
                );
                $collection->put($item->id, $item);
            }
        }

        return $collection;
    }

    /**
     * Hydrate raw stored condition data into a condition collection.
     *
     * @param  array<string, mixed>  $conditions
     */
    private function hydrateConditions(array $conditions): CartConditionCollection
    {
        $collection = new CartConditionCollection;
        foreach ($conditions as $conditionData) {
            if (isset($conditionData['name'])) {
                $condition = CartCondition::fromArray($conditionData);
                $collection->put($condition->getName(), $condition);
            }
        }

        return $collection;
    }

    /**
     * Run a read/modify/write cycle over cart items.
     *
     * The callback receives the freshly hydrated item collection and must
     * return the replacement collection, or null to skip the write. The
     * returned payload is committed against the exact revision it was
     * computed from; when a concurrent mutation wins the race the whole
     * callback is re-run against fresh content, never against the stale
     * precomputed payload.
     *
     * @param  Closure(CartCollection): (CartCollection|null)  $mutate
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $mutateMetadata
     * @return CartRevision|null The committed revision, or null when the callback skipped the write
     *
     * @throws CartConflictException When every bounded retry lost the race
     */
    private function mutateItems(Closure $mutate, bool $evaluateDynamicConditions = true, ?Closure $mutateMetadata = null): ?CartRevision
    {
        if ($evaluateDynamicConditions) {
            $this->evaluateDynamicConditionsIfDirty();
        }

        for ($attempt = 1; ; $attempt++) {
            $snapshot = $this->storage->getSnapshot($this->getIdentifier(), $this->instance());

            $metadata = $snapshot->metadata ?? [];
            $updatedMetadata = $mutateMetadata === null ? $metadata : $mutateMetadata($metadata);
            $updated = $mutate($this->hydrateItems($snapshot->items ?? []));

            $metadataChanged = CanonicalJson::normalize($updatedMetadata) !== CanonicalJson::normalize($metadata);

            if ($updated === null && ! $metadataChanged) {
                return null;
            }

            try {
                if ($metadataChanged) {
                    return $this->storage->putItems(
                        $this->getIdentifier(),
                        $this->instance(),
                        $updated?->toArray() ?? $snapshot->items ?? [],
                        $snapshot?->revision() ?? CartRevision::none(),
                        $updatedMetadata,
                    );
                }

                return $this->storage->putItems(
                    $this->getIdentifier(),
                    $this->instance(),
                    $updated->toArray(),
                    $snapshot?->revision() ?? CartRevision::none()
                );
            } catch (CartConflictException $exception) {
                if ($attempt >= self::MAX_MUTATION_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Run a read/modify/write cycle over cart conditions.
     *
     * Dynamic conditions are deliberately not evaluated here: condition
     * mutations are themselves invoked during dynamic evaluation and must
     * not recurse into it.
     *
     * @param  Closure(CartConditionCollection): (CartConditionCollection|null)  $mutate
     * @return bool Whether a mutation was committed
     *
     * @throws CartConflictException When every bounded retry lost the race
     */
    private function mutateConditions(Closure $mutate): bool
    {
        for ($attempt = 1; ; $attempt++) {
            $snapshot = $this->storage->getSnapshot($this->getIdentifier(), $this->instance());

            $updated = $mutate($this->hydrateConditions($snapshot->conditions ?? []));

            if ($updated === null) {
                return false;
            }

            try {
                $this->storage->putConditions(
                    $this->getIdentifier(),
                    $this->instance(),
                    $updated->toArray(),
                    $snapshot?->revision() ?? CartRevision::none()
                );

                return true;
            } catch (CartConflictException $exception) {
                if ($attempt >= self::MAX_MUTATION_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Check if cart is empty
     */
    public function isEmpty(): bool
    {
        return $this->getItems()->isEmpty();
    }

    /**
     * Get complete cart content (items, conditions, totals, etc.)
     * Includes all database columns for complete snapshots and auditing
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $this->syncConditionProviders();
        $this->evaluateDynamicConditionsIfDirty();

        $snapshot = $this->storageSnapshot();

        if ($snapshot === null) {
            $items = new CartCollection;
            $conditions = new CartConditionCollection;
            $subtotal = 0;
            $total = 0;
        } else {
            $items = $this->itemsFromStorageSnapshot($snapshot);
            $conditions = $this->conditionsFromStorageSnapshot($snapshot);
            $pipelineResult = $this->evaluateConditionPipeline(conditions: $conditions, items: $items);
            $subtotal = $pipelineResult->subtotal();
            $total = $pipelineResult->total();
        }

        return [
            'id' => $snapshot?->id,
            'identifier' => $this->getIdentifier(),
            'instance' => $this->instanceName,
            'version' => $snapshot?->version,
            'metadata' => $snapshot->metadata ?? [],
            'items' => $items->toArray(),
            'conditions' => $conditions->toArray(),
            'subtotal' => $subtotal,
            'total' => $total,
            'quantity' => (int) $items->sum('quantity'),
            'count' => $items->count(),
            'is_empty' => $items->isEmpty(),
            'created_at' => $snapshot?->createdAt,
            'updated_at' => $snapshot?->updatedAt,
        ];
    }

    /**
     * Get complete cart content (alias for content())
     *
     * @return array<string, mixed>
     */
    public function getContent(): array
    {
        return $this->content();
    }

    /**
     * Convert cart to array (alias for content())
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->content();
    }

    /**
     * Restore associated model from array format
     */
    private function restoreAssociatedModel(mixed $associatedData): object | string | null
    {
        if (is_string($associatedData)) {
            return $associatedData;
        }

        if (is_array($associatedData) && isset($associatedData['class'])) {
            $className = $associatedData['class'];

            if (! is_string($className) || ! class_exists($className)) {
                return null;
            }

            if (isset($associatedData['id']) && (is_int($associatedData['id']) || is_string($associatedData['id'])) && is_subclass_of($className, Model::class)) {
                $cacheKey = $className . ':' . $associatedData['id'];

                if (array_key_exists($cacheKey, $this->associatedModelCache)) {
                    return $this->associatedModelCache[$cacheKey];
                }

                try {
                    $model = $this->scopedAssociatedQuery($className, [$associatedData['id']])->first();
                    $this->associatedModelCache[$cacheKey] = $model;

                    return $model;
                } catch (Exception) {
                    return $className;
                }
            }

            return $className;
        }

        return null;
    }

    /**
     * Preload every associated model referenced by the given stored items with
     * one query per model class.
     *
     * @param  array<string, mixed>  $items
     */
    private function warmAssociatedModelCache(array $items): void
    {
        /** @var array<string, array<string, string|int>> $idsByClass */
        $idsByClass = [];

        foreach ($items as $itemData) {
            if (! is_array($itemData) || ! is_array($itemData['associated_model'] ?? null)) {
                continue;
            }

            $associatedData = $itemData['associated_model'];
            $className = $associatedData['class'] ?? null;
            $id = $associatedData['id'] ?? null;

            if (! is_string($className) || ! class_exists($className) || ! is_subclass_of($className, Model::class)) {
                continue;
            }

            if (! is_int($id) && ! is_string($id)) {
                continue;
            }

            $cacheKey = $className . ':' . $id;

            if (array_key_exists($cacheKey, $this->associatedModelCache)) {
                continue;
            }

            $idsByClass[$className][$cacheKey] = $id;
        }

        foreach ($idsByClass as $className => $keyedIds) {
            try {
                $models = $this->scopedAssociatedQuery($className, array_values(array_unique($keyedIds)))->get();
            } catch (Exception) {
                continue;
            }

            $found = [];

            foreach ($models as $model) {
                $found[(string) $model->getKey()] = $model;
            }

            foreach ($keyedIds as $cacheKey => $id) {
                $this->associatedModelCache[$cacheKey] = $found[(string) $id] ?? null;
            }
        }
    }

    /**
     * Build an owner-scoped lookup for associated models of one class.
     *
     * Models using the shared HasOwner trait are constrained to the cart
     * storage's owner tuple (or to global-only rows for global carts) so a
     * stored class+id pair can never resolve another owner's row.
     *
     * @param  array<int, string|int>  $ids
     * @return EloquentBuilder<Model>
     */
    private function scopedAssociatedQuery(string $className, array $ids): EloquentBuilder
    {
        /** @var Model $prototype */
        $prototype = new $className;

        $query = $prototype->newQuery()->whereIn($prototype->getKeyName(), $ids);

        if (! OwnerScopeConfigFactory::fromConfig('cart.owner')->enabled) {
            return $query;
        }

        if (! in_array(HasOwner::class, class_uses_recursive($className), true)) {
            return $query;
        }

        $scopeConfig = OwnerScopeConfigFactory::forModelClass($prototype::class);
        $owner = OwnerContext::fromTypeAndId($this->storage->getOwnerType(), $this->storage->getOwnerId());

        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            $owner,
            OwnerScopeConfigFactory::fromConfig('cart.owner')->includeGlobal,
            $scopeConfig->ownerTypeColumn,
            $scopeConfig->ownerIdColumn,
        );
    }
}
