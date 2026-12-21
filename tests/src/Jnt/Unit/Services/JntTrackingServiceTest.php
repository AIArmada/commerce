<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Data\TrackingDetailData;
use AIArmada\Jnt\Data\TrackingStatus;
use AIArmada\Jnt\Features\Orders\Actions\SyncOrderTracking;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\Actions\JntTrackingService;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper;
use AIArmada\Jnt\Services\JntExpressService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Helper function to create a TrackingDetailData object with all required fields
 *
 * @param  array<string, mixed>  $overrides
 */
function createTrackingDetail(array $overrides = []): TrackingDetailData
{
    $defaults = [
        'scanTime' => '2024-01-15 10:00:00',
        'description' => 'Test description',
        'scanTypeCode' => '100',
        'scanTypeName' => 'Test Type',
        'scanType' => 'SIGN',
    ];

    return new TrackingDetailData(
        scanTime: $overrides['scanTime'] ?? $defaults['scanTime'],
        description: $overrides['description'] ?? $defaults['description'],
        scanTypeCode: $overrides['scanTypeCode'] ?? $defaults['scanTypeCode'],
        scanTypeName: $overrides['scanTypeName'] ?? $defaults['scanTypeName'],
        scanType: $overrides['scanType'] ?? $defaults['scanType'],
        actualWeight: $overrides['actualWeight'] ?? null,
        scanNetworkTypeName: $overrides['scanNetworkTypeName'] ?? null,
        scanNetworkName: $overrides['scanNetworkName'] ?? null,
        staffName: $overrides['staffName'] ?? null,
        staffContact: $overrides['staffContact'] ?? null,
        scanNetworkContact: $overrides['scanNetworkContact'] ?? null,
        scanNetworkProvince: $overrides['scanNetworkProvince'] ?? null,
        scanNetworkCity: $overrides['scanNetworkCity'] ?? null,
        scanNetworkArea: $overrides['scanNetworkArea'] ?? null,
        signaturePictureUrl: $overrides['signaturePictureUrl'] ?? null,
        longitude: $overrides['longitude'] ?? null,
        latitude: $overrides['latitude'] ?? null,
        timeZone: $overrides['timeZone'] ?? null,
        scanNetworkCountry: $overrides['scanNetworkCountry'] ?? null,
    );
}

describe('JntTrackingService', function (): void {
    it('gets normalized status from tracking detail', function (): void {
        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('100', 'Delivered')
            ->andReturn(TrackingStatus::Delivered);

        $service = new JntTrackingService($expressService, $statusMapper);

        $detail = createTrackingDetail([
            'scanTypeCode' => '100',
            'description' => 'Delivered',
        ]);

        $status = $service->getNormalizedStatus($detail);

        expect($status)->toBe(TrackingStatus::Delivered);
    });

    it('returns Pending status when no details exist', function (): void {
        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);

        $service = new JntTrackingService($expressService, $statusMapper);

        $details = [];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT123456',
            orderId: 'ORDER123',
            details: $details,
        );

        $status = $service->getCurrentStatus($trackingData);

        expect($status)->toBe(TrackingStatus::Pending);
    });

    it('gets current status from the latest tracking detail by scan time', function (): void {
        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('100', 'Delivered')
            ->andReturn(TrackingStatus::Delivered);

        $service = new JntTrackingService($expressService, $statusMapper);

        $olderDetail = createTrackingDetail([
            'scanTime' => '2024-01-15 09:00:00',
            'scanTypeCode' => '10',
            'description' => 'Collected',
            'scanTypeName' => 'Pickup',
            'scanType' => 'PICKUP',
        ]);

        $newerDetail = createTrackingDetail([
            'scanTypeCode' => '100',
            'description' => 'Delivered',
            'scanTime' => '2024-01-15 10:00:00',
        ]);

        $details = [$olderDetail, $newerDetail];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT123456',
            orderId: 'ORDER123',
            details: $details,
        );

        $status = $service->getCurrentStatus($trackingData);

        expect($status)->toBe(TrackingStatus::Delivered);
    });

    it('falls back to description when a delivery code is unmapped', function (): void {
        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('602', 'Parcel signed by recipient')
            ->andReturn(TrackingStatus::Delivered);

        $service = new JntTrackingService($expressService, $statusMapper);

        $detail = createTrackingDetail([
            'scanTypeCode' => '602',
            'description' => 'Parcel signed by recipient',
            'scanTypeName' => 'Delivered',
            'scanType' => 'POD',
        ]);

        expect($service->getNormalizedStatus($detail))->toBe(TrackingStatus::Delivered);
    });

    it('tracks parcel via express service', function (): void {
        $detail = createTrackingDetail([
            'scanTypeCode' => '10',
            'scanTypeName' => 'Pickup',
            'scanTime' => '2024-01-15 10:00:00',
            'description' => 'Parcel picked up',
            'scanNetworkCity' => 'Kuala Lumpur',
            'scanNetworkProvince' => 'Wilayah Persekutuan',
        ]);

        $details = [$detail];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT123456',
            orderId: 'ORDER123',
            details: $details,
        );

        $expressService = Mockery::mock(JntExpressService::class);
        $expressService->shouldReceive('trackParcel')
            ->with('ORDER123', null)
            ->andReturn($trackingData);

        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('10', 'Parcel picked up')
            ->andReturn(TrackingStatus::PickedUp);

        $service = new JntTrackingService($expressService, $statusMapper);

        $result = $service->track('ORDER123');

        expect($result)->toBeArray();
        expect($result['tracking_number'])->toBe('JNT123456');
        expect($result['order_id'])->toBe('ORDER123');
        expect($result['current_status'])->toBe(TrackingStatus::PickedUp);
        expect($result['events'])->toHaveCount(1);
    });

    it('parses tracking data into normalized format', function (): void {
        $detail = createTrackingDetail([
            'scanTypeCode' => '30',
            'scanTypeName' => 'Arrival',
            'scanTime' => '2024-01-15 14:00:00',
            'description' => 'Arrived at hub',
            'scanNetworkName' => 'Central Hub',
        ]);

        $details = [$detail];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT789',
            orderId: null,
            details: $details,
        );

        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('30', 'Arrived at hub')
            ->andReturn(TrackingStatus::AtHub);

        $service = new JntTrackingService($expressService, $statusMapper);

        $result = $service->parseTrackingData($trackingData);

        expect($result['tracking_number'])->toBe('JNT789');
        expect($result['order_id'])->toBeNull();
        expect($result['current_status'])->toBe(TrackingStatus::AtHub);
        expect($result['events'])->toBeArray();
        expect($result['events'][0]['description'])->toBe('Arrived at hub');
    });

    it('formats location from tracking detail', function (): void {
        $detail = createTrackingDetail([
            'scanTypeCode' => '30',
            'scanTime' => '2024-01-15 14:00:00',
            'description' => 'Arrived',
            'scanNetworkArea' => 'Area A',
            'scanNetworkCity' => 'City B',
            'scanNetworkProvince' => 'Province C',
            'scanNetworkCountry' => 'MY',
        ]);

        $details = [$detail];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT123',
            orderId: null,
            details: $details,
        );

        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('30', 'Arrived')
            ->andReturn(TrackingStatus::AtHub);

        $service = new JntTrackingService($expressService, $statusMapper);

        $result = $service->parseTrackingData($trackingData);

        expect($result['events'][0]['location'])->toBe('Area A, City B, Province C, MY');
    });

    it('uses network name when location parts are empty', function (): void {
        $detail = createTrackingDetail([
            'scanTypeCode' => '30',
            'scanTime' => '2024-01-15 14:00:00',
            'description' => 'Arrived',
            'scanNetworkName' => 'Main Hub KL',
        ]);

        $details = [$detail];

        $trackingData = new TrackingData(
            trackingNumber: 'JNT123',
            orderId: null,
            details: $details,
        );

        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')
            ->with('30', 'Arrived')
            ->andReturn(TrackingStatus::AtHub);

        $service = new JntTrackingService($expressService, $statusMapper);

        $result = $service->parseTrackingData($trackingData);

        expect($result['events'][0]['location'])->toBe('Main Hub KL');
    });

    it('batches sync tracking for multiple orders', function (): void {
        $expressService = Mockery::mock(JntExpressService::class);
        $expressService->shouldReceive('trackParcel')
            ->andThrow(new Exception('API Error'));

        $statusMapper = Mockery::mock(JntStatusMapper::class);

        $service = new SyncOrderTracking($expressService, new JntTrackingService($expressService, $statusMapper));

        $order1 = new JntOrder;
        $order1->forceFill(['id' => 'test-id', 'tracking_number' => 'JNT001']);

        $result = $service->batchSyncTracking([$order1]);

        expect($result)->toHaveKey('successful');
        expect($result)->toHaveKey('failed');
        expect($result['failed'])->toHaveCount(1);
        expect($result['failed'][0]['error'])->toBe('API Error');
    });

    it('requires an owner context to fetch orders needing updates when owner scoping is enabled', function (): void {
        config()->set('jnt.owner.enabled', true);
        config()->set('jnt.owner.include_global', false);

        OwnerContext::setForRequest(null);

        JntOrder::query()->create([
            'order_id' => 'ORD-NEEDS-TRACKING-1',
            'customer_code' => 'CUST',
            'tracking_number' => 'JNT-TRACK-1',
        ]);

        $expressService = Mockery::mock(JntExpressService::class);
        $statusMapper = Mockery::mock(JntStatusMapper::class);

        $service = new SyncOrderTracking($expressService, new JntTrackingService($expressService, $statusMapper));

        expect(fn (): Collection => $service->getOrdersNeedingTrackingUpdate(limit: 10))
            ->toThrow(AuthorizationException::class);
    });

    it('uses uuid v7 ids and rejects unencodable tracking payloads during sync', function (): void {
        config()->set('jnt.owner.enabled', false);

        $order = JntOrder::query()->create([
            'order_id' => 'ORD-SYNC-UTF8-1',
            'customer_code' => 'CUST',
            'tracking_number' => 'JNT-SYNC-UTF8-1',
            'status' => 'pending',
        ]);

        $validDetail = new TrackingDetailData(
            scanTime: '2024-01-15 10:00:00',
            description: 'Delivered at café/hub',
            scanTypeCode: '602',
            scanTypeName: 'Delivered',
            scanType: 'POD',
            signUrl: 'https://example.test/sig/1',
        );
        $invalidDetail = new TrackingDetailData(
            scanTime: '2024-01-16 10:00:00',
            description: 'Corrupt detail',
            scanTypeCode: '602',
            scanTypeName: 'Delivered',
            scanType: 'POD',
            remark: "\xB1\x31",
        );

        $expressService = Mockery::mock(JntExpressService::class);
        $expressService->shouldReceive('trackParcel')
            ->twice()
            ->with(trackingNumber: 'JNT-SYNC-UTF8-1')
            ->andReturn(
                new TrackingData(trackingNumber: 'JNT-SYNC-UTF8-1', orderId: 'ORD-SYNC-UTF8-1', details: [$validDetail]),
                new TrackingData(trackingNumber: 'JNT-SYNC-UTF8-1', orderId: 'ORD-SYNC-UTF8-1', details: [$invalidDetail]),
            );

        $statusMapper = Mockery::mock(JntStatusMapper::class);
        $statusMapper->shouldReceive('resolve')->andReturn(TrackingStatus::Delivered);

        $service = new SyncOrderTracking($expressService, new JntTrackingService($expressService, $statusMapper));

        $service->syncOrderTracking($order);

        $event = JntTrackingEvent::query()->where('order_id', $order->id)->sole();
        expect(Str::isUuid($event->id, 7))->toBeTrue()
            ->and($event->payload)->toBeArray()
            ->and($event->payload['desc'])->toBe('Delivered at café/hub')
            ->and($event->payload['signUrl'])->toBe('https://example.test/sig/1');

        expect(fn (): JntOrder => $service->syncOrderTracking($order->refresh()))
            ->toThrow(JsonException::class)
            ->and(JntTrackingEvent::query()->where('order_id', $order->id)->count())->toBe(1);
    });
});
