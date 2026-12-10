<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Orders\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Features\Orders\Api\OrdersApi;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrderItem;
use Throwable;

final readonly class EloquentOrdersApi implements OrdersApi
{
    public function orderModelClass(): string
    {
        return JntOrder::class;
    }

    public function normalizedStatus(array $attributes): TrackingStatus
    {
        return $this->modelFromAttributes($attributes)->getNormalizedStatus();
    }

    public function isCancellable(array $attributes): bool
    {
        return $this->modelFromAttributes($attributes)->isCancellable();
    }

    public function isAccessible(string $orderId, bool $exists): bool
    {
        if (! $exists) {
            return false;
        }

        if (! OwnerScopeConfigFactory::forModelClass(JntOrder::class)->enabled) {
            return true;
        }

        try {
            OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $orderId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function isAccessibleForPrint(string $orderId): bool
    {
        if (! OwnerScopeConfigFactory::fromConfig('jnt.owner')->enabled) {
            return true;
        }

        try {
            OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $orderId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function itemsForOrder(string $orderId, int $limit): array
    {
        $items = JntOrderItem::query()
            ->where('order_id', $orderId)
            ->oldest('created_at')
            ->limit($limit)
            ->get();

        $rows = [];

        foreach ($items as $item) {
            $rows[] = $item->getAttributes();
        }

        return $rows;
    }

    public function orderReferenceForWebhook(mixed $orderId, mixed $ownerType, mixed $ownerId): ?string
    {
        $config = OwnerScopeConfigFactory::forModelClass(JntOrder::class);
        $recordConfig = OwnerScopeConfigFactory::fromConfig('jnt.owner');
        $query = JntOrder::query()->whereKey($orderId);

        if ($config->enabled) {
            $query->where($config->ownerTypeColumn, $ownerType)
                ->where($config->ownerIdColumn, $ownerId);
        }

        $reference = $query->first()?->order_id;

        return is_string($reference) ? $reference : null;
    }

    /** @param array<string, mixed> $attributes */
    private function modelFromAttributes(array $attributes): JntOrder
    {
        $model = new JntOrder;
        $model->setRawAttributes($attributes, true);

        return $model;
    }
}
