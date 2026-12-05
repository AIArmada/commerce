<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentJnt\FilamentJntTestCase;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper;

uses(FilamentJntTestCase::class);

it('memoizes normalized status per model instance', function (): void {
    $order = new JntOrder([
        'last_status_code' => '602',
        'last_status' => 'Parcel signed by recipient',
    ]);

    $mapperCalls = 0;
    $mapper = Mockery::mock(JntStatusMapper::class);
    $mapper->shouldReceive('resolve')->andReturnUsing(function () use (&$mapperCalls): TrackingStatus {
        $mapperCalls++;

        return $mapperCalls === 1 ? TrackingStatus::Delivered : TrackingStatus::InTransit;
    });
    app()->instance(JntStatusMapper::class, $mapper);

    expect($order->getNormalizedStatus())->toBe(TrackingStatus::Delivered)
        ->and($order->getNormalizedStatus())->toBe(TrackingStatus::Delivered)
        ->and($order->getNormalizedStatus())->toBe(TrackingStatus::Delivered)
        ->and($mapperCalls)->toBe(1);

    $order->last_status = 'Out for delivery';

    expect($order->getNormalizedStatus())->toBe(TrackingStatus::InTransit)
        ->and($mapperCalls)->toBe(2);

    Mockery::close();
});

it('memoizes tracking event status per model instance', function (): void {
    $event = new JntTrackingEvent([
        'scan_type_code' => '100',
        'description' => 'Delivered',
    ]);

    $mapperCalls = 0;
    $mapper = Mockery::mock(JntStatusMapper::class);
    $mapper->shouldReceive('resolve')->andReturnUsing(function () use (&$mapperCalls): TrackingStatus {
        $mapperCalls++;

        return TrackingStatus::Delivered;
    });
    app()->instance(JntStatusMapper::class, $mapper);

    expect($event->getNormalizedStatus())->toBe(TrackingStatus::Delivered)
        ->and($event->getNormalizedStatus())->toBe(TrackingStatus::Delivered)
        ->and($mapperCalls)->toBe(1);

    Mockery::close();
});
