<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Features\Orders\Api\ReadTrackingOrderOwner;
use AIArmada\Jnt\Features\Tracking\Api\TrackingApi;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;

final readonly class EloquentTrackingApi implements TrackingApi
{
    public function __construct(
        private ReadTrackingOrderOwner $orderOwners,
    ) {}

    public function trackingEventModelClass(): string
    {
        return JntTrackingEvent::class;
    }

    public function normalizedStatus(array $attributes): TrackingStatus
    {
        $model = new JntTrackingEvent;
        $model->setRawAttributes($attributes, true);

        return $model->getNormalizedStatus();
    }

    public function eventsForOrder(string $orderId, int $limit): array
    {
        $config = OwnerScopeConfigFactory::forModelClass(JntTrackingEvent::class);
        $query = JntTrackingEvent::query()->where('order_id', $orderId);

        if ($config->enabled) {
            $owner = $this->orderOwners->findForEvent($orderId);
            $query->where($config->ownerTypeColumn, $owner?->ownerType)
                ->where($config->ownerIdColumn, $owner?->ownerId);
        }

        $rows = [];

        foreach ($query->latest('scan_time')->limit($limit)->get() as $event) {
            $rows[] = $event->getAttributes();
        }

        return $rows;
    }
}
