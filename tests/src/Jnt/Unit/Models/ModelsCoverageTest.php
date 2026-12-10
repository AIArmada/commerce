<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrderItem;
use AIArmada\Jnt\Features\Orders\Models\JntOrderParcel;
use AIArmada\Jnt\Features\Tracking\Actions\StoreJntWebhookLog;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

describe('JntOrder model', function (): void {
    it('uses the canonical logical table name', function (): void {
        $order = new JntOrder;
        expect($order->getTable())->toBe('jnt_orders');
    });

    it('has correct fillable attributes', function (): void {
        $order = new JntOrder;
        $fillable = $order->getFillable();

        expect($fillable)->toContain('order_id');
        expect($fillable)->toContain('tracking_number');
        expect($fillable)->toContain('customer_code');
        expect($fillable)->toContain('sender');
        expect($fillable)->toContain('receiver');
        expect($fillable)->toContain('metadata');
        expect($fillable)->toContain('owner_type');
        expect($fillable)->toContain('owner_id');
    });

    it('casts attributes correctly', function (): void {
        $order = new JntOrder;
        $casts = $order->getCasts();

        expect($casts['package_quantity'])->toBe('integer');
        expect($casts['pickup_start_at'])->toBe('immutable_datetime');
        expect($casts['sender'])->toBe('array');
        expect($casts['receiver'])->toBe('array');
        expect($casts['metadata'])->toBe('array');
    });

    it('checks if order is delivered', function (): void {
        $order = new JntOrder;
        $order->delivered_at = null;
        expect($order->isDelivered())->toBeFalse();

        $order->delivered_at = now();
        expect($order->isDelivered())->toBeTrue();
    });

    it('checks if order has problem', function (): void {
        $order = new JntOrder;
        $order->problem_at = null;
        expect($order->hasProblem())->toBeFalse();

        $order->problem_at = now();
        expect($order->hasProblem())->toBeTrue();
    });

    it('defines items relationship', function (): void {
        $order = new JntOrder;
        $relation = $order->items();

        expect($relation)->toBeInstanceOf(HasMany::class);
        expect($relation->getRelated())->toBeInstanceOf(JntOrderItem::class);
    });

    it('defines parcels relationship', function (): void {
        $order = new JntOrder;
        $relation = $order->parcels();

        expect($relation)->toBeInstanceOf(HasMany::class);
        expect($relation->getRelated())->toBeInstanceOf(JntOrderParcel::class);
    });

    it('applies owner scope when disabled', function (): void {
        config(['jnt.owner.enabled' => false]);
        $order = new JntOrder;
        $query = $order->newQuery();

        $scopedQuery = $order->scopeForOwner($query);

        expect($scopedQuery)->toBe($query);
    });
});

describe('JntOrderItem model', function (): void {
    it('uses the canonical logical table name', function (): void {
        $item = new JntOrderItem;
        expect($item->getTable())->toBe('jnt_order_items');
    });

    it('has correct fillable attributes', function (): void {
        $item = new JntOrderItem;
        $fillable = $item->getFillable();

        expect($fillable)->toContain('order_id');
        expect($fillable)->toContain('name');
        expect($fillable)->toContain('english_name');
        expect($fillable)->toContain('description');
        expect($fillable)->toContain('quantity');
        expect($fillable)->toContain('weight_grams');
        expect($fillable)->toContain('unit_price_minor');
        expect($fillable)->toContain('currency');
        expect($fillable)->toContain('metadata');
    });

    it('casts attributes correctly', function (): void {
        $item = new JntOrderItem;
        $casts = $item->getCasts();

        expect($casts['quantity'])->toBe('integer');
        expect($casts['weight_grams'])->toBe('integer');
        expect($casts['metadata'])->toBe('array');
    });

    it('calculates weight in kilograms', function (): void {
        $item = new JntOrderItem;
        $item->weight_grams = 1500;

        expect($item->getWeightInKilograms())->toBe(1.5);
    });

    it('calculates total price', function (): void {
        $item = new JntOrderItem;
        $item->unit_price_minor = 2550;
        $item->quantity = 3;

        expect($item->getTotalPriceMinor())->toBe(7650);
    });

    it('defines order relationship', function (): void {
        $item = new JntOrderItem;
        $relation = $item->order();

        expect($relation)->toBeInstanceOf(BelongsTo::class);
        expect($relation->getRelated())->toBeInstanceOf(JntOrder::class);
    });
});

describe('JntOrderParcel model', function (): void {
    it('uses the canonical logical table name', function (): void {
        $parcel = new JntOrderParcel;
        expect($parcel->getTable())->toBe('jnt_order_parcels');
    });

    it('has correct fillable attributes', function (): void {
        $parcel = new JntOrderParcel;
        $fillable = $parcel->getFillable();

        expect($fillable)->toContain('order_id');
        expect($fillable)->toContain('sequence');
        expect($fillable)->toContain('tracking_number');
        expect($fillable)->toContain('actual_weight');
        expect($fillable)->toContain('length');
        expect($fillable)->toContain('width');
        expect($fillable)->toContain('height');
        expect($fillable)->toContain('metadata');
    });

    it('casts attributes correctly', function (): void {
        $parcel = new JntOrderParcel;
        $casts = $parcel->getCasts();

        expect($casts['sequence'])->toBe('integer');
        expect($casts['metadata'])->toBe('array');
    });

    it('calculates volume correctly', function (): void {
        $parcel = new JntOrderParcel;
        $parcel->length = '10';
        $parcel->width = '20';
        $parcel->height = '30';

        expect($parcel->getVolume())->toBe(6000.0);

        $parcel->width = null;
        expect($parcel->getVolume())->toBeNull();
    });

    it('defines order relationship', function (): void {
        $parcel = new JntOrderParcel;
        $relation = $parcel->order();

        expect($relation)->toBeInstanceOf(BelongsTo::class);
        expect($relation->getRelated())->toBeInstanceOf(JntOrder::class);
    });
});

describe('JntTrackingEvent model', function (): void {
    it('uses the canonical logical table name', function (): void {
        $event = new JntTrackingEvent;
        expect($event->getTable())->toBe('jnt_tracking_events');
    });

    it('has correct fillable attributes', function (): void {
        $event = new JntTrackingEvent;
        $fillable = $event->getFillable();

        expect($fillable)->toContain('order_id');
        expect($fillable)->toContain('tracking_number');
        expect($fillable)->toContain('scan_type_code');
        expect($fillable)->toContain('scan_time');
        expect($fillable)->toContain('description');
        expect($fillable)->toContain('payload');
    });

    it('includes the event hash column in the schema', function (): void {
        $event = new JntTrackingEvent;

        expect(Schema::hasColumn($event->getTable(), 'event_hash'))->toBeTrue();
    });

    it('casts attributes correctly', function (): void {
        $event = new JntTrackingEvent;
        $casts = $event->getCasts();

        expect($casts['scan_time'])->toBe('immutable_datetime');
        expect($casts['scan_network_id'])->toBe('integer');
        expect($casts['payload'])->toBe('array');
    });

    it('checks if event is delivered', function (): void {
        $event = new JntTrackingEvent;
        $event->scan_type_code = '100';

        expect($event->isDelivered())->toBeTrue();

        $event->scan_type_code = '10';
        expect($event->isDelivered())->toBeFalse();
    });

    it('checks if event is collected', function (): void {
        $event = new JntTrackingEvent;
        $event->scan_type_code = '10';

        expect($event->isCollected())->toBeTrue();

        $event->scan_type_code = '100';
        expect($event->isCollected())->toBeFalse();
    });

    it('checks if event has problem', function (): void {
        $event = new JntTrackingEvent;
        $event->problem_type = null;
        expect($event->hasProblem())->toBeFalse();

        $event->problem_type = 'DAMAGED';
        expect($event->hasProblem())->toBeTrue();
    });

    it('builds location string from parts', function (): void {
        $event = new JntTrackingEvent;
        $event->scan_network_area = 'Area A';
        $event->scan_network_city = 'City B';
        $event->scan_network_province = 'Province C';
        $event->scan_network_country = 'Country D';

        expect($event->getLocation())->toBe('Area A, City B, Province C, Country D');
    });

    it('filters empty location parts', function (): void {
        $event = new JntTrackingEvent;
        $event->scan_network_area = null;
        $event->scan_network_city = 'City B';
        $event->scan_network_province = null;
        $event->scan_network_country = 'Country D';

        expect($event->getLocation())->toBe('City B, Country D');
    });

});

describe('JNT webhook log storage', function (): void {
    it('uses the canonical logical table name', function (): void {
        $modelClass = app(ReadWebhookCalls::class)->modelClass();
        $log = new $modelClass;

        expect($log->getTable())->toBe('webhook_calls');
    });

    it('stores webhook attributes through the JNT store action', function (): void {
        config(['jnt.owner.enabled' => false]);

        $record = app(StoreJntWebhookLog::class)->handle([
            'tracking_number' => 'TRK-1',
            'digest' => 'abc',
            'headers' => ['digest' => ['x']],
            'payload' => ['provider' => 'jnt'],
            'processing_status' => StoreJntWebhookLog::STATUS_PENDING,
            'processing_error' => 'boom',
            'processed_at' => '2026-01-01 00:00:00',
        ]);

        expect($record->extension('tracking_number'))->toBe('TRK-1')
            ->and($record->extension('digest'))->toBe('abc')
            ->and($record->headers)->toBe(['digest' => ['x']])
            ->and($record->payload)->toBe(['provider' => 'jnt'])
            ->and($record->extension('processing_status'))->toBe('pending')
            ->and($record->extension('processing_error'))->toBe('boom')
            ->and($record->processedAt)->not->toBeNull();
    });

    it('casts attributes correctly', function (): void {
        $log = new WebhookRecord;
        $casts = $log->getCasts();

        expect($casts['headers'])->toBe('array');
        expect($casts['payload'])->toBe('array');
        expect($casts['processed_at'])->toBe('immutable_datetime');
    });

    it('records processed, failed and pending processing statuses', function (): void {
        config(['jnt.owner.enabled' => false]);

        foreach ([StoreJntWebhookLog::STATUS_PROCESSED, StoreJntWebhookLog::STATUS_FAILED, StoreJntWebhookLog::STATUS_PENDING] as $status) {
            $record = app(StoreJntWebhookLog::class)->handle([
                'tracking_number' => 'TRK-' . $status,
                'processing_status' => $status,
            ]);

            expect($record->extension('processing_status'))->toBe($status);
        }
    });

    it('has correct status constants', function (): void {
        expect(StoreJntWebhookLog::STATUS_PENDING)->toBe('pending');
        expect(StoreJntWebhookLog::STATUS_PROCESSED)->toBe('processed');
        expect(StoreJntWebhookLog::STATUS_FAILED)->toBe('failed');
    });

});
