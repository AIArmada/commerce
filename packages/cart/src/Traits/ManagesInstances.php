<?php

declare(strict_types=1);

namespace AIArmada\Cart\Traits;

use AIArmada\Cart\Events\CartCleared;
use AIArmada\Cart\Events\CartDestroyed;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Cart\Storage\StorageInterface;

trait ManagesInstances
{
    /**
     * Get the current instance name
     */
    public function instance(): string
    {
        return $this->instanceName;
    }

    /**
     * Alias for instance() - provides consistent API naming.
     */
    public function getInstanceName(): string
    {
        return $this->instance();
    }

    /**
     * Get the storage interface
     */
    public function storage(): StorageInterface
    {
        return $this->storage;
    }

    /**
     * Set the current cart instance
     */
    public function setInstance(string $name): static
    {
        if (isset($this->cartFactory)) {
            return $this->cartFactory->cloneForInstance($this, $name);
        }

        return new static(
            $this->storage,
            $this->identifier,
            $this->events,
            $name,
            $this->eventsEnabled,
            $this->conditionResolver,
            $this->conditionProviderRegistry,
            $this->cartFactory,
            $this->pipelineFactory,
            $this->conditionTypeHandlerRegistry,
        );
    }

    /**
     * Check if a cart exists in storage
     *
     * @param  string|null  $identifier  Cart identifier (defaults to current)
     * @param  string|null  $instance  Instance name (defaults to current)
     */
    public function exists(?string $identifier = null, ?string $instance = null): bool
    {
        $identifier ??= $this->getIdentifier();
        $instance ??= $this->instance();

        return $this->storage->has($identifier, $instance);
    }

    /**
     * Completely remove cart from storage
     *
     * Unlike clear() which empties items/conditions/metadata but keeps the cart structure,
     * destroy() completely removes the cart from storage and dispatches CartDestroyed event.
     *
     * @param  string|null  $identifier  Cart identifier (defaults to current)
     * @param  string|null  $instance  Instance name (defaults to current)
     */
    public function destroy(?string $identifier = null, ?string $instance = null): void
    {
        $identifier ??= $this->getIdentifier();
        $instance ??= $this->instance();

        $this->storage->forget($identifier, $instance);

        if ($identifier === $this->getIdentifier() && $instance === $this->instance()) {
            $this->invalidatePipelineCache();
        }

        $ownerType = $this->storage->getOwnerType();
        $ownerId = $this->storage->getOwnerId();

        $this->dispatchEvent(new CartDestroyed(
            identifier: $identifier,
            instance: $instance,
            cartId: null,
            owner_type: $ownerType,
            owner_id: $ownerId,
        ));
    }

    /**
     * Destroy the cart only while the committed revision is still current.
     *
     * Used by automatic empty-cart handling: the emptying mutation committed
     * at this revision must not destroy a newer write from an event listener
     * or a concurrent request. The CartDestroyed event is only dispatched
     * when the guarded removal actually applied.
     */
    private function destroyIfUnchanged(CartRevision $revision): void
    {
        $identifier = $this->getIdentifier();
        $instance = $this->instance();

        if (! $this->storage->forgetIfUnchanged($identifier, $instance, $revision)) {
            return;
        }

        $this->invalidatePipelineCache();

        $this->dispatchEvent(new CartDestroyed(
            identifier: $identifier,
            instance: $instance,
            cartId: null,
            owner_type: $this->storage->getOwnerType(),
            owner_id: $this->storage->getOwnerId(),
        ));
    }

    /**
     * Get all cart instances for an identifier
     *
     * @param  string|null  $identifier  Cart identifier (defaults to current)
     * @return array<string> Array of instance names
     */
    public function instances(?string $identifier = null): array
    {
        $identifier ??= $this->getIdentifier();

        return $this->storage->getInstances($identifier);
    }

    /**
     * Clear the entire cart (items, conditions, metadata) but preserve the cart structure
     *
     * This method removes all items, conditions, and metadata from the cart while keeping
     * the cart entity itself in storage. This is useful when an admin wants to manually
     * refill a cart from scratch while maintaining the same cart identifier and instance.
     *
     * Unlike destroy() which completely removes the cart from storage, clear() resets
     * the cart to an empty state ready for new content.
     *
     * @param  string|null  $identifier  Cart identifier (defaults to current)
     * @param  string|null  $instance  Instance name (defaults to current)
     */
    public function clear(?string $identifier = null, ?string $instance = null): bool
    {
        $identifier ??= $this->getIdentifier();
        $instance ??= $this->instance();

        $this->storage->clearAll($identifier, $instance);

        $this->invalidatePipelineCache();

        $this->dispatchEvent(new CartCleared($this));

        return true;
    }

    /**
     * Clear the cart only while the committed revision is still current.
     *
     * Used by automatic empty-cart handling: the emptying mutation committed
     * at this revision must not clear a newer write from an event listener or
     * a concurrent request. The CartCleared event is only dispatched when the
     * guarded clear actually applied.
     */
    public function clearIfUnchanged(CartRevision $revision): void
    {
        if (! $this->storage->clearAllIfUnchanged($this->getIdentifier(), $this->instance(), $revision)) {
            return;
        }

        $this->invalidatePipelineCache();

        $this->dispatchEvent(new CartCleared($this));
    }
}
