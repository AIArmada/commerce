<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\Persistence;

use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Contracts\InventoryableInterface;
use AIArmada\Inventory\Data\ReservationLine;
use AIArmada\Inventory\Data\ReservationOutcome;
use AIArmada\Inventory\Exceptions\InvalidReservationTransition;
use AIArmada\Inventory\Exceptions\ReservationReferenceConflict;
use AIArmada\Inventory\Features\Reservations\Models\InventoryReservation;
use AIArmada\Inventory\Features\Reservations\Queries\ExpiredReservations;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class CheckoutReservationService implements CheckoutReservationServiceInterface
{
    public function __construct(
        private readonly InventoryAllocationService $allocationService,
    ) {}

    /** @param list<ReservationLine> $lines */
    public function reserve(string $reference, array $lines, int $ttlSeconds): ReservationOutcome
    {
        if ($ttlSeconds <= 0 || mb_trim($reference) === '') {
            throw new InvalidArgumentException('Reservation reference and TTL must be valid.');
        }

        // Serializes concurrent reserves for the same reference. NULL-owner
        // rows defeat the composite unique key, so the service lock remains
        // the serializer for global references even when a partial unique
        // index provides an additional database guard.
        return Cache::lock($this->reservationLockKey($reference), 10)->block(5, function () use (
            $reference,
            $lines,
            $ttlSeconds,
        ): ReservationOutcome {
            return $this->attemptReserve($reference, $lines, $ttlSeconds);
        });
    }

    /**
     * @param  list<ReservationLine>  $lines
     */
    private function attemptReserve(string $reference, array $lines, int $ttlSeconds): ReservationOutcome
    {
        $outcome = $this->reserveInTransaction($reference, $lines, $ttlSeconds);

        if ($outcome instanceof ReservationReferenceConflict) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * @param  list<ReservationLine>  $lines
     */
    private function reserveInTransaction(string $reference, array $lines, int $ttlSeconds): ReservationOutcome | ReservationReferenceConflict
    {
        return DB::transaction(function () use ($reference, $lines, $ttlSeconds): ReservationOutcome | ReservationReferenceConflict {
            $resolvedLines = $this->resolveLines($reference, $lines);
            $lineSnapshot = array_map(
                static fn (array $line): array => ['requested' => $line['quantity'], 'reserved' => $line['quantity']],
                $resolvedLines,
            );

            $owner = $this->resolveOwner();
            $expiresAt = CarbonImmutable::now()->addSeconds($ttlSeconds);

            $group = $this->findGroupForOwner($reference, $owner);

            if ($group instanceof InventoryReservation) {
                return $this->idempotentOutcome($reference, $group, $lineSnapshot);
            }

            $group = new InventoryReservation;
            $group->forceFill([
                'reference' => $reference,
                'owner_type' => $owner['type'],
                'owner_id' => $owner['id'],
                'status' => InventoryReservation::STATE_RESERVED,
                'line_snapshot' => $lineSnapshot,
                'ttl_seconds' => $ttlSeconds,
                'expires_at' => $expiresAt,
            ]);

            try {
                DB::transaction(static function () use ($group): void {
                    if (! $group->save()) {
                        throw new RuntimeException('Inventory reservation creation was cancelled.');
                    }
                });
            } catch (UniqueConstraintViolationException $exception) {
                $group = $this->findGroupForOwner($reference, $owner);

                if (! $group instanceof InventoryReservation) {
                    throw $exception;
                }

                return $this->idempotentOutcome($reference, $group, $lineSnapshot);
            }

            foreach ($resolvedLines as $resolvedLine) {
                $this->allocationService->allocate(
                    model: $resolvedLine['model'],
                    quantity: $resolvedLine['quantity'],
                    cartId: $reference,
                    ttlMinutes: max(1, (int) ceil($ttlSeconds / 60)),
                    reservationGroupId: $group->id,
                );
            }

            $group->refresh();

            return $this->outcome($group);
        }, 3);
    }

    /**
     * @param  array<string, array{requested: int, reserved: int}>  $lineSnapshot
     */
    private function idempotentOutcome(string $reference, InventoryReservation $group, array $lineSnapshot): ReservationOutcome | ReservationReferenceConflict
    {
        $this->expireIfNeeded($group);

        if ($group->status === InventoryReservation::STATE_RESERVED
            && CanonicalJson::normalize($group->line_snapshot) === CanonicalJson::normalize($lineSnapshot)) {
            return $this->outcome($group);
        }

        return new ReservationReferenceConflict(
            $reference,
            'A reservation for this reference already exists in state: ' . $group->status,
        );
    }

    /**
     * @param  array{type: string|null, id: string|int|null}  $owner
     */
    private function findGroupForOwner(string $reference, array $owner): ?InventoryReservation
    {
        /** @var InventoryReservation|null $group */
        $group = InventoryReservation::query()
            ->where('reference', $reference)
            ->where('owner_type', $owner['type'])
            ->where('owner_id', $owner['id'])
            ->lockForUpdate()
            ->first();

        return $group;
    }

    private function reservationLockKey(string $reference): string
    {
        $owner = $this->resolveOwner();

        return 'inventory-reservation:' . hash('sha256', implode('|', [
            $reference,
            (string) $owner['type'],
            (string) $owner['id'],
        ]));
    }

    public function release(string $reference): ReservationOutcome
    {
        return DB::transaction(function () use ($reference): ReservationOutcome {
            $group = $this->lockGroup($reference);

            if ($group === null) {
                return new ReservationOutcome(reference: $reference, state: 'not_found');
            }

            $this->expireIfNeeded($group);

            if ($group->status === InventoryReservation::STATE_RELEASED || $group->status === InventoryReservation::STATE_EXPIRED) {
                return $this->outcome($group);
            }

            if ($group->status !== InventoryReservation::STATE_RESERVED) {
                throw new InvalidReservationTransition($reference, $group->status, InventoryReservation::STATE_RELEASED);
            }

            $this->allocationService->releaseAllForReservationGroup($group->id);
            if (! $group->update(['status' => InventoryReservation::STATE_RELEASED, 'expires_at' => CarbonImmutable::now()])) {
                throw new RuntimeException('Inventory reservation update was cancelled.');
            }

            return $this->outcome($group);
        });
    }

    public function commit(string $reference, string $orderId): ReservationOutcome
    {
        if (mb_trim($orderId) === '') {
            throw new InvalidArgumentException('Order ID is required to commit a reservation.');
        }

        $outcome = DB::transaction(function () use ($reference, $orderId): ReservationOutcome | InvalidReservationTransition {
            $group = $this->lockGroup($reference);

            if ($group === null) {
                return new ReservationOutcome(reference: $reference, state: 'not_found');
            }

            $this->expireIfNeeded($group);

            if ($group->status === InventoryReservation::STATE_COMMITTED) {
                if ($group->order_id !== $orderId) {
                    throw new ReservationReferenceConflict($reference, 'The reservation has already been committed to another order.');
                }

                return $this->outcome($group);
            }

            if ($group->status !== InventoryReservation::STATE_RESERVED) {
                return new InvalidReservationTransition($reference, $group->status, InventoryReservation::STATE_COMMITTED);
            }

            $this->allocationService->commitReservationGroup($group->id, $reference, $orderId);
            if (! $group->update(['status' => InventoryReservation::STATE_COMMITTED, 'order_id' => $orderId])) {
                throw new RuntimeException('Inventory reservation update was cancelled.');
            }

            return $this->outcome($group);
        });

        if ($outcome instanceof InvalidReservationTransition) {
            throw $outcome;
        }

        return $outcome;
    }

    public function commitByCartAcrossOwners(string $cartId, string $orderId): bool
    {
        $owner = InventoryOwnerScope::resolveOwner();

        if ($owner !== null) {
            $group = $this->findGroupForOwner($cartId, [
                'type' => $owner->getMorphClass(),
                'id' => $owner->getKey(),
            ]);

            if (! $group instanceof InventoryReservation) {
                return false;
            }

            OwnerContext::withOwner($owner, fn (): ReservationOutcome => $this->commit($cartId, $orderId));

            return true;
        }

        $groups = $this->findGroupsAcrossOwners($cartId);

        if ($groups->count() > 1) {
            throw new ReservationReferenceConflict(
                $cartId,
                'Reservation reference matches multiple owners and cannot be committed ambiguously.',
            );
        }

        $group = $groups->first();

        if (! $group instanceof InventoryReservation) {
            return false;
        }

        $groupOwner = $group->owner_type === null && $group->owner_id === null
            ? null
            : OwnerContext::fromTypeAndIdOrFail($group->owner_type, $group->owner_id);

        OwnerContext::withOwner($groupOwner, fn (): ReservationOutcome => $this->commit($cartId, $orderId));

        return true;
    }

    /**
     * @return Collection<int, InventoryReservation>
     */
    private function findGroupsAcrossOwners(string $reference): Collection
    {
        if (mb_trim($reference) === '') {
            return new Collection;
        }

        return InventoryReservation::query()
            ->withoutOwnerScope()
            ->where('reference', $reference)
            ->orderBy('id')
            ->limit(2)
            ->get();
    }

    public function extend(string $reference, int $ttlSeconds): ReservationOutcome
    {
        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Reservation TTL must be positive.');
        }

        return DB::transaction(function () use ($reference, $ttlSeconds): ReservationOutcome {
            $group = $this->lockGroup($reference);

            if ($group === null) {
                return new ReservationOutcome(reference: $reference, state: 'not_found');
            }

            $this->expireIfNeeded($group);

            if ($group->status !== InventoryReservation::STATE_RESERVED) {
                return $this->outcome($group);
            }

            $newExpiry = CarbonImmutable::now()->addSeconds($ttlSeconds);
            if (! $group->update(['ttl_seconds' => $ttlSeconds, 'expires_at' => $newExpiry])) {
                throw new RuntimeException('Inventory reservation update was cancelled.');
            }

            $this->allocationService->extendReservationGroupAllocations($group->id, max(1, (int) ceil($ttlSeconds / 60)));

            return $this->outcome($group);
        });
    }

    public function find(string $reference): ReservationOutcome
    {
        return DB::transaction(function () use ($reference): ReservationOutcome {
            $group = $this->lockGroup($reference);

            if ($group === null) {
                return new ReservationOutcome(reference: $reference, state: 'not_found');
            }

            $this->expireIfNeeded($group);

            return $this->outcome($group);
        });
    }

    /**
     * Release expired allocations and remove reservation groups past retention.
     *
     * @return int Number of reservation groups removed.
     */
    public function cleanupExpiredReservations(): int
    {
        $keepExpiredForMinutes = max(0, (int) config('inventory.cleanup.keep_expired_for_minutes', 0));
        $deleted = 0;
        $lastId = null;

        do {
            $batch = DB::transaction(function () use ($keepExpiredForMinutes, &$lastId): array {
                $now = CarbonImmutable::now();
                $query = (new ExpiredReservations)->query($now);

                if ($lastId !== null) {
                    $query->where('id', '>', $lastId);
                }

                $groups = $query->orderBy('id')->limit(100)->lockForUpdate()->get();

                $batchDeleted = 0;

                foreach ($groups as $group) {
                    $lastId = $group->id;

                    if ($group->status === InventoryReservation::STATE_RESERVED) {
                        $this->expireIfNeeded($group);

                        if ($keepExpiredForMinutes > 0) {
                            continue;
                        }

                        if (! $group->delete()) {
                            throw new RuntimeException('Inventory reservation deletion was cancelled.');
                        }

                        $batchDeleted++;

                        continue;
                    }

                    if ($keepExpiredForMinutes > 0
                        && $group->updated_at !== null
                        && $group->updated_at > $now->subMinutes($keepExpiredForMinutes)) {
                        continue;
                    }

                    $this->allocationService->releaseAllForReservationGroup($group->id);

                    if (! $group->delete()) {
                        throw new RuntimeException('Inventory reservation deletion was cancelled.');
                    }

                    $batchDeleted++;
                }

                return ['deleted' => $batchDeleted, 'processed' => $groups->count()];
            });

            $deleted += $batch['deleted'];
        } while ($batch['processed'] === 100);

        return $deleted;
    }

    private function outcome(InventoryReservation $group): ReservationOutcome
    {
        return new ReservationOutcome(
            reference: $group->reference,
            state: $group->status,
            expiresAt: $group->expires_at?->toIso8601String(),
            orderId: $group->order_id,
            lines: CanonicalJson::normalize($group->line_snapshot),
        );
    }

    /**
     * @param  list<ReservationLine>  $lines
     * @return array<string, array{model: Model, quantity: int}>
     */
    private function resolveLines(string $reference, array $lines): array
    {
        if ($lines === []) {
            throw new ReservationReferenceConflict($reference, 'A reservation requires at least one valid line.');
        }

        $resolved = [];

        foreach ($lines as $line) {
            if ($line->quantity <= 0) {
                throw new InvalidArgumentException('Quantity must be positive');
            }

            $model = $this->resolveInventoryModel($line);

            if ($model === null) {
                throw new ReservationReferenceConflict($reference, 'Inventory model could not be resolved for a requested line.');
            }

            $key = $model->getMorphClass() . ':' . $model->getKey();
            $previous = $resolved[$key]['quantity'] ?? 0;

            if ($line->quantity > PHP_INT_MAX - $previous) {
                throw new InvalidArgumentException('Aggregate reservation demand exceeds the supported quantity.');
            }

            $resolved[$key] = [
                'model' => $model,
                'quantity' => $previous + $line->quantity,
            ];
        }

        ksort($resolved);

        return $resolved;
    }

    private function expireIfNeeded(InventoryReservation $group): void
    {
        if (! $group->isExpired() || $group->status === InventoryReservation::STATE_EXPIRED) {
            return;
        }

        $this->allocationService->releaseAllForReservationGroup($group->id);
        if (! $group->update(['status' => InventoryReservation::STATE_EXPIRED])) {
            throw new RuntimeException('Inventory reservation update was cancelled.');
        }
        $group->refresh();
    }

    private function lockGroup(string $reference): ?InventoryReservation
    {
        if (mb_trim($reference) === '') {
            throw new InvalidArgumentException('Reservation reference is required.');
        }

        return $this->findGroupForOwner($reference, $this->resolveOwner());
    }

    /** @return array{type: string|null, id: string|int|null} */
    private function resolveOwner(): array
    {
        $owner = InventoryOwnerScope::resolveOwner();

        if (InventoryOwnerScope::isEnabled()) {
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        if ($owner === null) {
            return ['type' => null, 'id' => null];
        }

        return [
            'type' => $owner->getMorphClass(),
            'id' => $owner->getKey(),
        ];
    }

    private function resolveInventoryModel(ReservationLine $line): ?Model
    {
        if ($line->inventoryableType !== null || $line->inventoryableId !== null) {
            if ($line->inventoryableType === null || $line->inventoryableId === null || $line->inventoryableId === '') {
                return null;
            }

            $class = Relation::getMorphedModel($line->inventoryableType) ?? $line->inventoryableType;

            if (! $this->isAllowedInventoryableClass($class)) {
                return null;
            }

            /** @var class-string<Model> $class */
            return $this->validModelKey($class, $line->inventoryableId) ? $class::query()->find($line->inventoryableId) : null;
        }

        if ($line->variantId !== null) {
            $class = config('inventory.models.variant') ?? Variant::class;

            if (! is_string($class) || ! $this->isAllowedInventoryableClass($class)) {
                return null;
            }

            /** @var class-string<Model> $class */
            if (! $this->validModelKey($class, $line->variantId)) {
                return null;
            }

            $query = $class::query();

            if (is_a($class, Variant::class, true)) {
                if (! Str::isUuid($line->productId)) {
                    return null;
                }

                $query->where('product_id', $line->productId);
            }

            return $query->find($line->variantId);
        }

        $class = config('inventory.models.product') ?? Product::class;

        if (! is_string($class) || ! $this->isAllowedInventoryableClass($class)) {
            return null;
        }

        /** @var class-string<Model> $class */
        return $this->validModelKey($class, $line->productId) ? $class::query()->find($line->productId) : null;
    }

    /** @param class-string<Model> $class */
    private function validModelKey(string $class, string $id): bool
    {
        return mb_trim($id) !== ''
            && (! in_array(HasUuids::class, class_uses_recursive($class), true) || Str::isUuid($id));
    }

    private function isAllowedInventoryableClass(string $class): bool
    {
        if (! is_a($class, Model::class, true)) {
            return false;
        }

        $variantClass = config('inventory.models.variant');
        $productClass = config('inventory.models.product');

        foreach ([$variantClass, $productClass, Variant::class, Product::class] as $configured) {
            if (is_string($configured) && ($class === $configured || is_a($class, $configured, true))) {
                return true;
            }
        }

        if (is_a($class, InventoryableInterface::class, true)) {
            return true;
        }

        return \interface_exists('AIArmada\\Products\\Contracts\\Inventoryable')
            && is_a($class, 'AIArmada\\Products\\Contracts\\Inventoryable', true);
    }
}
