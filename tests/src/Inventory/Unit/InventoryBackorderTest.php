<?php

declare(strict_types=1);

use AIArmada\Inventory\Enums\BackorderPriority;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Backorders\Persistence\BackorderService;
use AIArmada\Inventory\Features\Backorders\States\Cancelled;
use AIArmada\Inventory\Features\Backorders\States\Expired;
use AIArmada\Inventory\Features\Backorders\States\Fulfilled;
use AIArmada\Inventory\Features\Backorders\States\PartiallyFulfilled;
use AIArmada\Inventory\Features\Backorders\States\Pending;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

describe('InventoryBackorder', function (): void {
    it('inventoryable relationship', function (): void {
        $backorder = new InventoryBackorder;
        $relation = $backorder->inventoryable();
        expect($relation)->toBeInstanceOf(MorphTo::class);
    });

    it('location relationship', function (): void {
        $backorder = new InventoryBackorder;
        $relation = $backorder->location();
        expect($relation)->toBeInstanceOf(BelongsTo::class);
    });

    it('scope open filters correctly', function (): void {
        InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000001',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);
        InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000002',
            'status' => PartiallyFulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);
        InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000003',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $open = InventoryBackorder::open()->get();
        expect($open)->toHaveCount(2);
    });

    it('scope pending filters correctly', function (): void {
        InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000004',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);
        InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000005',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $pending = InventoryBackorder::pending()->get();
        expect($pending)->toHaveCount(1);
        expect($pending->first()->status)->toBeInstanceOf(Pending::class);
    });

    it('is closed', function (): void {
        $fulfilled = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000006',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 10,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $pending = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000007',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        expect($fulfilled->isClosed())->toBeTrue();
        expect($pending->isClosed())->toBeFalse();
    });

    it('is overdue', function (): void {
        $overdue = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000008',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
            'promised_at' => now()->subDay(),
        ]);

        $notOverdue = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000009',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
            'promised_at' => now()->addDay(),
        ]);

        expect($overdue->isOverdue())->toBeTrue();
        expect($notOverdue->isOverdue())->toBeFalse();
    });

    it('can fulfill', function (): void {
        $canFulfill = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000010',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $cannotFulfill = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000011',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 10,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        expect($canFulfill->canFulfill())->toBeTrue();
        expect($cannotFulfill->canFulfill())->toBeFalse();
    });

    it('can cancel', function (): void {
        $canCancel = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000012',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $cannotCancel = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000013',
            'status' => Cancelled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 10,
            'requested_at' => now(),
        ]);

        expect($canCancel->canCancel())->toBeTrue();
        expect($cannotCancel->canCancel())->toBeFalse();
    });

    it('fulfill partial', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000014',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->fulfill($backorder, 5);

        expect($result)->toBeTrue();
        expect($backorder->fresh()->quantity_fulfilled)->toBe(5);
        expect($backorder->fresh()->status)->toBeInstanceOf(PartiallyFulfilled::class);
    });

    it('fulfill complete', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000015',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->fulfill($backorder, 10);

        expect($result)->toBeTrue();
        expect($backorder->fresh()->quantity_fulfilled)->toBe(10);
        expect($backorder->fresh()->status)->toBeInstanceOf(Fulfilled::class);
        expect($backorder->fresh()->fulfilled_at)->not->toBeNull();
    });

    it('fulfill returns false when cannot fulfill', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000016',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 10,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->fulfill($backorder, 5);

        expect($result)->toBeFalse();
    });

    it('cancel partial', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000017',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->cancel($backorder, 5, 'Customer request');

        expect($result)->toBeTrue();
        expect($backorder->fresh()->quantity_cancelled)->toBe(5);
        expect($backorder->fresh()->metadata['cancellation_reason'])->toBe('Customer request');
    });

    it('cancel full', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000018',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->cancel($backorder, 10);

        expect($result)->toBeTrue();
        expect($backorder->fresh()->quantity_cancelled)->toBe(10);
        expect($backorder->fresh()->status)->toBeInstanceOf(Cancelled::class);
        expect($backorder->fresh()->cancelled_at)->not->toBeNull();
    });

    it('cancel returns false when cannot cancel', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000019',
            'status' => Cancelled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 10,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->cancel($backorder, 5);

        expect($result)->toBeFalse();
    });

    it('expire', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000020',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->expire($backorder);

        expect($result)->toBeTrue();
        expect($backorder->fresh()->status)->toBeInstanceOf(Expired::class);
        expect($backorder->fresh()->cancelled_at)->not->toBeNull();
    });

    it('expire returns false when not open', function (): void {
        $backorder = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000021',
            'status' => Fulfilled::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 10,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->expire($backorder);

        expect($result)->toBeFalse();
    });

    it('escalate', function (): void {
        $lowPriority = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000022',
            'status' => Pending::class,
            'priority' => BackorderPriority::Low,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        $result = app(BackorderService::class)->escalate($lowPriority);

        expect($result)->toBeTrue();
        expect($lowPriority->fresh()->priority)->toBe(BackorderPriority::Normal);
    });

    it('escalate from normal to high', function (): void {
        $normalPriority = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000023',
            'status' => Pending::class,
            'priority' => BackorderPriority::Normal,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        app(BackorderService::class)->escalate($normalPriority);

        expect($normalPriority->fresh()->priority)->toBe(BackorderPriority::High);
    });

    it('escalate from high to urgent', function (): void {
        $highPriority = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000024',
            'status' => Pending::class,
            'priority' => BackorderPriority::High,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        app(BackorderService::class)->escalate($highPriority);

        expect($highPriority->fresh()->priority)->toBe(BackorderPriority::Urgent);
    });

    it('escalate stays at urgent', function (): void {
        $urgentPriority = InventoryBackorder::create([
            'inventoryable_type' => 'Test',
            'inventoryable_id' => '018f0000-0000-7000-8000-000000000025',
            'status' => Pending::class,
            'priority' => BackorderPriority::Urgent,
            'quantity_requested' => 10,
            'quantity_fulfilled' => 0,
            'quantity_cancelled' => 0,
            'requested_at' => now(),
        ]);

        app(BackorderService::class)->escalate($urgentPriority);

        expect($urgentPriority->fresh()->priority)->toBe(BackorderPriority::Urgent);
    });
});
