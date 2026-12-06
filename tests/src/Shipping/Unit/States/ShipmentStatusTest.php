<?php

declare(strict_types=1);

use AIArmada\Shipping\Data\TrackingStatus;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\States\Cancelled;
use AIArmada\Shipping\Features\Shipments\States\Delivered;
use AIArmada\Shipping\Features\Shipments\States\Draft;
use AIArmada\Shipping\Features\Shipments\States\InTransit;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\ShipmentStatus;
use AIArmada\Shipping\Features\Shipments\States\Shipped;

it('uses the state machine as the canonical shipment status registry', function (): void {
    expect(ShipmentStatus::normalize(Draft::class))->toBe('draft')
        ->and(ShipmentStatus::normalize(Pending::class))->toBe('pending')
        ->and(ShipmentStatus::resolveStateClassFor('shipped'))->toBe(Shipped::class)
        ->and(ShipmentStatus::options())->toMatchArray([
            'draft' => 'Draft',
            'pending' => 'Pending',
            'delivered' => 'Delivered',
        ]);
});

it('keeps behavior and normalization on canonical shipment state instances', function (): void {
    $shipment = new Shipment;
    $pending = new Pending($shipment);
    $delivered = new Delivered($shipment);
    $inTransit = new InTransit($shipment);
    $cancelled = new Cancelled($shipment);

    expect($pending->isPending())->toBeTrue()
        ->and($pending->isCancellable())->toBeTrue()
        ->and($pending->toTrackingStatus())->toBe(TrackingStatus::AwaitingPickup)
        ->and($delivered->isDelivered())->toBeTrue()
        ->and($delivered->isTerminal())->toBeTrue()
        ->and($delivered->transitionableStates())->toBeEmpty()
        ->and(ShipmentStatus::normalize($inTransit))->toBe('in_transit')
        ->and($cancelled->isTerminal())->toBeTrue()
        ->and($cancelled->transitionableStates())->toBeEmpty();
});
