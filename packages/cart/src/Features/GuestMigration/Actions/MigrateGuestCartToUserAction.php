<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\GuestMigration\Actions;

use AIArmada\Cart\Contracts\CartMergeStrategyInterface;
use AIArmada\Cart\Events\CartMerged;
use AIArmada\Cart\Exceptions\CartConflictException;
use AIArmada\Cart\Exceptions\InvalidCartItemException;
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;
use AIArmada\Cart\Services\CartFactory;
use AIArmada\Cart\Storage\CartRevision;
use AIArmada\Cart\Storage\StorageInterface;
use AIArmada\Cart\Support\CartLimits;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class MigrateGuestCartToUserAction
{
    private const MAX_MERGE_ATTEMPTS = 3;

    public function __construct(
        private CartMergeStrategyRegistry $strategyRegistry,
        private ?StorageInterface $storage = null,
        private ?CartFactory $cartFactory = null,
        private ?CartMergeStrategyInterface $mergeStrategy = null,
    ) {}

    private function resolveStorage(): StorageInterface
    {
        if ($this->storage !== null) {
            return $this->storage;
        }

        if (function_exists('app')) {
            return app(StorageInterface::class);
        }

        throw new RuntimeException('Cart storage is not available');
    }

    private function resolveGlobalStorage(): StorageInterface
    {
        $storage = $this->resolveStorage();
        $ownerType = $storage->getOwnerType();

        if ($ownerType !== null) {
            return $storage->withOwner(null);
        }

        return $storage;
    }

    /**
     * @param  int|string  $userId  The user ID that will become the new cart identifier
     * @param  string  $instance  The cart instance name (e.g., 'default', 'wishlist')
     * @param  string  $sessionId  The guest session ID (cart identifier) to migrate from
     */
    public function execute(int | string $userId, string $instance, string $sessionId, ?CartMergeStrategyInterface $strategy = null, ?string $strategyName = null): bool
    {
        return $this->migrate($userId, $instance, $sessionId, $strategy, $strategyName) !== null;
    }

    /** @return array{guestItems: array<string, mixed>, userItems: array<string, mixed>}|null */
    private function migrate(
        int | string $userId,
        string $instance,
        string $sessionId,
        ?CartMergeStrategyInterface $strategy = null,
        ?string $strategyName = null,
    ): ?array {
        $guestIdentifier = $sessionId;
        $userIdentifier = (string) $userId;

        if ($guestIdentifier === '') {
            throw new InvalidArgumentException('A non-empty guest identifier is required to migrate a guest cart.');
        }

        if ($userIdentifier === '') {
            throw new InvalidArgumentException('A non-empty user identifier is required to migrate a guest cart.');
        }

        $mergeStrategy = $strategy ?? $this->mergeStrategy ?? $this->strategyRegistry->resolveFromConfig($strategyName);
        $resolvedStrategyName = $strategyName !== null && $this->strategyRegistry->has($strategyName)
            ? $strategyName
            : ($strategyName !== null ? 'add_quantities' : $mergeStrategy::class);

        $guestStorage = $this->resolveGlobalStorage();
        $targetStorage = $this->resolveStorage();

        $merged = $this->applyMerge(
            $guestStorage,
            $targetStorage,
            $guestIdentifier,
            $userIdentifier,
            $instance,
            $mergeStrategy,
        );

        if ($merged === null) {
            return null;
        }

        if (config('cart.events', true)) {
            $this->dispatchCartMergedEvent(
                instance: $instance,
                guestIdentifier: $guestIdentifier,
                userIdentifier: $userIdentifier,
                guestItems: $merged['guestItems'],
                userItems: $merged['userItems'],
                totalItemsMerged: $this->sumItemQuantities($merged['guestItems']),
                hadConflicts: $this->hasMergeConflicts($merged['guestItems'], $merged['userItems']),
                mergeStrategy: $mergeStrategy,
                strategyName: $resolvedStrategyName,
                guestStorage: $guestStorage,
                targetStorage: $targetStorage,
            );
        }

        return $merged;
    }

    public function withMergeStrategy(CartMergeStrategyInterface $strategy): static
    {
        return new self($this->strategyRegistry, $this->storage, $this->cartFactory, $strategy);
    }

    /** @return object{success: bool, itemsMerged: int, message: string} */
    public function executeForUser(Model | int | string $user, string $instance, ?string $sessionId): object
    {
        if ($sessionId === null || $sessionId === '') {
            return (object) [
                'success' => false,
                'itemsMerged' => 0,
                'conflicts' => collect(),
                'message' => 'No guest session to migrate',
            ];
        }

        $userId = $user instanceof Model ? $user->getKey() : $user;

        if ($userId === null || $userId === '') {
            return (object) [
                'success' => false,
                'itemsMerged' => 0,
                'conflicts' => collect(),
                'message' => 'Cannot migrate cart: the user has no usable ID.',
            ];
        }

        try {
            $merged = $this->migrate($userId, $instance, $sessionId);
            $success = $merged !== null;

            return (object) [
                'success' => $success,
                'itemsMerged' => $merged !== null ? $this->sumItemQuantities($merged['guestItems']) : 0,
                'conflicts' => collect(),
                'message' => $success ? 'Cart migration completed successfully' : 'No items to migrate',
            ];
        } catch (Exception $e) {
            return (object) [
                'success' => false,
                'itemsMerged' => 0,
                'conflicts' => collect(),
                'message' => 'Migration failed: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * @return array{guestItems: array<string, mixed>, userItems: array<string, mixed>}|null The item sets merged, or null when the source cart no longer has items
     */
    private function applyMerge(
        StorageInterface $guestStorage,
        StorageInterface $targetStorage,
        string $guestIdentifier,
        string $userIdentifier,
        string $instance,
        CartMergeStrategyInterface $mergeStrategy,
    ): ?array {
        for ($attempt = 1; ; $attempt++) {
            try {
                $guestSnapshot = $guestStorage->getSnapshot($guestIdentifier, $instance);

                if ($guestSnapshot === null || $guestSnapshot->items === []) {
                    return null;
                }

                $userSnapshot = $targetStorage->getSnapshot($userIdentifier, $instance);

                if ($userSnapshot?->id === $guestSnapshot->id) {
                    return null;
                }

                $guestItems = $guestSnapshot->items;
                $userItems = $userSnapshot->items ?? [];

                $mergedItems = $this->mergeItems($guestItems, $userItems, $mergeStrategy);
                $mergedConditions = $this->mergeConditions($guestSnapshot->conditions, $userSnapshot->conditions ?? []);
                $mergedMetadata = array_merge($guestSnapshot->metadata, $userSnapshot->metadata ?? []);

                DB::transaction(function () use ($guestStorage, $targetStorage, $guestIdentifier, $userIdentifier, $instance, $mergedItems, $mergedConditions, $mergedMetadata, $guestSnapshot, $userSnapshot): void {
                    $targetStorage->commitMergeTransfer(
                        $guestStorage,
                        $guestIdentifier,
                        $userIdentifier,
                        $instance,
                        $mergedItems,
                        $mergedConditions,
                        $mergedMetadata,
                        $guestSnapshot->revision(),
                        $userSnapshot?->revision() ?? CartRevision::none(),
                    );
                });

                return ['guestItems' => $guestItems, 'userItems' => $userItems];
            } catch (CartConflictException $exception) {
                if ($attempt >= self::MAX_MERGE_ATTEMPTS) {
                    throw $exception;
                }

            }
        }
    }

    /**
     * @param  array<string, mixed>  $guestItems
     * @param  array<string, mixed>  $userItems
     * @return array<string, mixed>
     */
    private function mergeItems(array $guestItems, array $userItems, CartMergeStrategyInterface $mergeStrategy): array
    {
        $limits = CartLimits::fromConfig();
        $mergedItems = $userItems;

        foreach ($guestItems as $itemId => $guestItemData) {
            if (! is_array($guestItemData)) {
                throw new InvalidCartItemException("Cannot merge corrupt cart item [{$itemId}]: row is not an array.");
            }

            $existingItem = $userItems[$itemId] ?? null;

            if (is_array($existingItem)) {
                $newQuantity = $mergeStrategy->resolveConflict(
                    $this->coerceMergeQuantity($existingItem['quantity'] ?? 0),
                    $this->coerceMergeQuantity($guestItemData['quantity'] ?? 0),
                );

                $mergedItems[$itemId]['quantity'] = max(1, min($newQuantity, $limits->maxItemQuantity));
            } else {
                $guestItemData['quantity'] = max(1, min(
                    $this->coerceMergeQuantity($guestItemData['quantity'] ?? 0),
                    $limits->maxItemQuantity
                ));

                $mergedItems[$itemId] = $guestItemData;
            }
        }

        if (count($mergedItems) > $limits->maxItems) {
            throw new InvalidCartItemException(
                "Merged cart would contain more than {$limits->maxItems} items."
            );
        }

        return $mergedItems;
    }

    private function coerceMergeQuantity(mixed $quantity): int
    {
        return is_numeric($quantity) ? (int) $quantity : 0;
    }

    /**
     * @param  array<string, mixed>  $guestConditions
     * @param  array<string, mixed>  $userConditions
     * @return array<string, mixed>
     */
    private function mergeConditions(array $guestConditions, array $userConditions): array
    {
        $mergedConditions = $userConditions;

        foreach ($guestConditions as $conditionName => $conditionData) {
            if (! isset($mergedConditions[$conditionName])) {
                $mergedConditions[$conditionName] = $conditionData;
            }
        }

        return $mergedConditions;
    }

    /**
     * @param  array<string, mixed>  $items
     */
    private function sumItemQuantities(array $items): int
    {
        $sum = 0;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = $item['quantity'] ?? 0;
            $sum += is_numeric($quantity) ? (int) $quantity : 0;
        }

        return $sum;
    }

    /**
     * @param  array<string, mixed>  $guestItems
     * @param  array<string, mixed>  $userItems
     */
    private function hasMergeConflicts(array $guestItems, array $userItems): bool
    {
        foreach ($guestItems as $itemId => $guestItemData) {
            if (isset($userItems[$itemId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $guestItems
     * @param  array<string, mixed>  $userItems
     */
    private function dispatchCartMergedEvent(
        string $instance,
        string $guestIdentifier,
        string $userIdentifier,
        array $guestItems,
        array $userItems,
        int $totalItemsMerged,
        bool $hadConflicts,
        CartMergeStrategyInterface $mergeStrategy,
        string $strategyName,
        StorageInterface $guestStorage,
        StorageInterface $targetStorage,
    ): void {
        $factory = $this->cartFactory ?? app(CartFactory::class);

        event(new CartMerged(
            targetCart: $factory->withStorage($targetStorage)->make($userIdentifier, $instance),
            sourceCart: $factory->withStorage($guestStorage)->make($guestIdentifier, $instance),
            totalItemsMerged: $totalItemsMerged,
            mergeStrategy: $strategyName,
            hadConflicts: $hadConflicts,
            originalSourceIdentifier: $guestIdentifier,
            originalTargetIdentifier: $userIdentifier,
        ));
    }
}
