<?php

declare(strict_types=1);

namespace AIArmada\Cart\Features\Snapshots\Queries;

use AIArmada\Cart\Data\AbandonedCartRecoveryData;
use AIArmada\Cart\Data\CartSnapshotData;
use AIArmada\Cart\Data\CartStatsData;
use AIArmada\Cart\Data\SnapshotExportData;
use AIArmada\Cart\Features\Snapshots\Actions\ClearLiveCart;
use AIArmada\Cart\Features\Snapshots\Actions\DestroyLiveCart;
use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotItem;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Throwable;

final readonly class EloquentSnapshotsApi implements SnapshotsApi
{
    public function __construct(
        private ClearLiveCart $clearLiveCart,
        private DestroyLiveCart $destroyLiveCart,
        private CartInstanceManager $cartInstances,
    ) {}

    public function snapshotModelClass(): string
    {
        return CartSnapshot::class;
    }

    public function snapshotItemModelClass(): string
    {
        return CartSnapshotItem::class;
    }

    public function snapshotTable(): string
    {
        return (new CartSnapshot)->getTable();
    }

    public function ownerScopingEnabled(): bool
    {
        return CartSnapshot::ownerScopingEnabled();
    }

    public function includeGlobalRecords(): bool
    {
        return CartSnapshot::includeGlobalRecords();
    }

    public function clearLiveCart(string $snapshotId): void
    {
        $this->clearLiveCart->execute($this->snapshotForAction($snapshotId));
    }

    public function destroyLiveCart(string $snapshotId): void
    {
        $this->destroyLiveCart->execute($this->snapshotForAction($snapshotId));
    }

    public function cartSummary(string $snapshotId): CartSnapshotData
    {
        return $this->snapshot($snapshotId)->toSnapshotData();
    }

    public function abandonedCartCountSince(CarbonImmutable $since): int
    {
        return CartSnapshot::query()->forOwner(includeGlobal: CartSnapshot::includeGlobalRecords())
            ->whereNotNull('checkout_abandoned_at')
            ->where('checkout_abandoned_at', '>=', $since)
            ->count();
    }

    public function cartStats(): CartStatsData
    {
        $base = CartSnapshot::query()->forOwner(includeGlobal: CartSnapshot::includeGlobalRecords());
        $recentCutoff = CarbonImmutable::now()->subMinutes(30);
        $highValueThreshold = (int) config('cart.snapshots.analytics.high_value_threshold_minor', 10000);
        $yesterday = CarbonImmutable::now()->subDay();

        $counts = (clone $base)
            ->selectRaw(
                'SUM(CASE WHEN last_activity_at >= ? THEN 1 ELSE 0 END) AS active_carts',
                [$recentCutoff],
            )
            ->selectRaw(
                'SUM(CASE WHEN items_count > ? AND last_activity_at >= ? THEN 1 ELSE 0 END) AS carts_with_items',
                [0, $recentCutoff],
            )
            ->selectRaw(
                'SUM(CASE WHEN checkout_started_at IS NOT NULL AND checkout_abandoned_at IS NULL THEN 1 ELSE 0 END) AS checkouts_in_progress',
            )
            ->selectRaw(
                'SUM(CASE WHEN checkout_abandoned_at >= ? THEN 1 ELSE 0 END) AS recent_abandonments',
                [$recentCutoff],
            )
            ->selectRaw(
                'SUM(CASE WHEN total >= ? THEN 1 ELSE 0 END) AS high_value_carts',
                [$highValueThreshold],
            )
            ->selectRaw(
                'SUM(CASE WHEN checkout_started_at IS NOT NULL AND checkout_started_at >= ? THEN 1 ELSE 0 END) AS checkouts_started_24h',
                [$yesterday],
            )
            ->selectRaw(
                'SUM(CASE WHEN checkout_abandoned_at IS NOT NULL AND checkout_abandoned_at >= ? THEN 1 ELSE 0 END) AS abandoned_24h',
                [$yesterday],
            )
            ->first();

        $totalsByCurrency = (clone $base)
            ->where('items_count', '>', 0)
            ->selectRaw('currency, SUM(total) as total_sum')
            ->groupBy('currency')
            ->orderByDesc('total_sum')
            ->get()
            ->map(static function (CartSnapshot $row): array {
                $currency = $row->getAttribute('currency');

                return [
                    'currency' => is_string($currency) && $currency !== '' ? $currency : null,
                    'total' => (int) $row->getAttribute('total_sum'),
                ];
            })
            ->values()
            ->all();

        $start = CarbonImmutable::now()->subDays(6)->startOfDay();

        $countsByDay = CartSnapshot::query()->forOwner(includeGlobal: CartSnapshot::includeGlobalRecords())
            ->where('items_count', '>', 0)
            ->where('updated_at', '>=', $start)
            ->selectRaw('DATE(updated_at) as day, COUNT(*) as aggregate')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('aggregate', 'day');

        $chart = [];
        for ($i = 6; $i >= 0; $i--) {
            $chart[] = (int) ($countsByDay[CarbonImmutable::now()->subDays($i)->toDateString()] ?? 0);
        }

        return new CartStatsData(
            activeCarts: (int) ($counts?->getAttribute('active_carts') ?? 0),
            cartsWithItems: (int) ($counts?->getAttribute('carts_with_items') ?? 0),
            checkoutsInProgress: (int) ($counts?->getAttribute('checkouts_in_progress') ?? 0),
            recentAbandonments: (int) ($counts?->getAttribute('recent_abandonments') ?? 0),
            highValueCarts: (int) ($counts?->getAttribute('high_value_carts') ?? 0),
            checkoutsStarted24h: (int) ($counts?->getAttribute('checkouts_started_24h') ?? 0),
            abandoned24h: (int) ($counts?->getAttribute('abandoned_24h') ?? 0),
            totalsByCurrency: array_values($totalsByCurrency),
            activeChart: $chart,
        );
    }

    public function distinctCartInstances(): array
    {
        return CartSnapshot::query()->forOwner(includeGlobal: CartSnapshot::includeGlobalRecords())
            ->select('instance')
            ->distinct()
            ->orderBy('instance')
            ->pluck('instance', 'instance')
            ->mapWithKeys(static fn (mixed $value, mixed $key): array => [(string) $key => (string) $value])
            ->toArray();
    }

    public function distinctCartCurrencies(): array
    {
        return CartSnapshot::query()->forOwner(includeGlobal: CartSnapshot::includeGlobalRecords())
            ->select('currency')
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency', 'currency')
            ->mapWithKeys(static fn (mixed $value, mixed $key): array => [(string) $key => (string) $value])
            ->toArray();
    }

    public function exportSnapshot(string $snapshotId): SnapshotExportData
    {
        if (CartSnapshot::ownerScopingEnabled()) {
            /** @var CartSnapshot $snapshot */
            $snapshot = OwnerWriteGuard::findOrFailForOwner(
                CartSnapshot::class,
                $snapshotId,
                includeGlobal: false,
                message: 'Cart is not accessible in the current owner scope.',
            );
        } else {
            $snapshot = $this->snapshot($snapshotId);
        }

        $config = CartSnapshot::ownerScopeConfig();
        $ownerType = $snapshot->getAttribute($config->ownerTypeColumn);
        $ownerId = $snapshot->getAttribute($config->ownerIdColumn);

        return new SnapshotExportData(
            id: (string) $snapshot->getKey(),
            identifier: $snapshot->identifier,
            instance: $snapshot->instance,
            ownerType: is_string($ownerType) ? $ownerType : null,
            ownerId: is_string($ownerId) || is_int($ownerId) ? $ownerId : null,
            items: is_array($snapshot->items) ? $snapshot->items : null,
            conditions: is_array($snapshot->conditions) ? $snapshot->conditions : null,
            metadata: is_array($snapshot->metadata) ? $snapshot->metadata : null,
        );
    }

    public function abandonedCartRecoveryData(string $snapshotId, ?string $ownerType, string | int | null $ownerId): ?AbandonedCartRecoveryData
    {
        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
        } catch (Throwable) {
            return null;
        }

        $snapshot = OwnerContext::withOwner($owner, static fn (): ?CartSnapshot => CartSnapshot::query()->forOwner($owner, false)->find($snapshotId));

        if (! $snapshot instanceof CartSnapshot) {
            return null;
        }

        $items = is_array($snapshot->items) ? array_values($snapshot->items) : [];
        $firstItem = $items[0] ?? [];
        $itemAttributes = is_array($firstItem['attributes'] ?? null) ? $firstItem['attributes'] : [];
        $preferredDate = $itemAttributes['preferred_date'] ?? null;

        return new AbandonedCartRecoveryData(
            identifier: $snapshot->identifier,
            instance: $snapshot->instance,
            total: (int) $snapshot->total,
            currency: $snapshot->currency,
            firstItemName: is_string($firstItem['name'] ?? null) ? $firstItem['name'] : null,
            preferredDate: is_string($preferredDate) ? $preferredDate : null,
        );
    }

    public function liveCartId(string $instance, string $identifier, ?string $ownerType, string | int | null $ownerId): ?string
    {
        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
        } catch (Throwable) {
            return null;
        }

        return OwnerContext::withOwner($owner, fn (): ?string => $this->cartInstances->resolve($instance, $identifier)->getId());
    }

    private function snapshot(string $snapshotId): CartSnapshot
    {
        return CartSnapshot::query()->findOrFail($snapshotId);
    }

    private function snapshotForAction(string $snapshotId): CartSnapshot
    {
        return CartSnapshot::query()->withoutGlobalScope(OwnerScope::class)->findOrFail($snapshotId);
    }
}
