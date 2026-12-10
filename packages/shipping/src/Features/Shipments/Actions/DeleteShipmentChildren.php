<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Actions;

use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentEvent;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentItem;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentLabel;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentOperation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class DeleteShipmentChildren
{
    public function handle(Shipment $shipment): void
    {
        DB::transaction(function () use ($shipment): void {
            ShipmentItem::query()->where('shipment_id', $shipment->getKey())
                ->chunkById(500, function (Collection $children): void {
                    ShipmentItem::query()->whereKey($children->modelKeys())->delete();
                });

            ShipmentEvent::query()->where('shipment_id', $shipment->getKey())
                ->chunkById(500, function (Collection $children): void {
                    ShipmentEvent::query()->whereKey($children->modelKeys())->delete();
                });

            ShipmentLabel::query()->where('shipment_id', $shipment->getKey())
                ->chunkById(500, function (Collection $children): void {
                    ShipmentLabel::query()->whereKey($children->modelKeys())->delete();
                });

            ShipmentOperation::query()->where('shipment_id', $shipment->getKey())
                ->chunkById(500, function (Collection $children): void {
                    ShipmentOperation::query()->whereKey($children->modelKeys())->delete();
                });
        });
    }
}
