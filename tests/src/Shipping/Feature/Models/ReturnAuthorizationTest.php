<?php

declare(strict_types=1);

use AIArmada\Shipping\Enums\ReturnReason;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorizationItem;
use AIArmada\Shipping\Features\Returns\States\RmaApproved;
use AIArmada\Shipping\Features\Returns\States\RmaDraft;
use AIArmada\Shipping\Features\Returns\States\RmaPending;
use AIArmada\Shipping\Features\Shipments\Api\ReadReturnShipment;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use Illuminate\Database\Eloquent\Relations\HasMany;

describe('ReturnAuthorization Model', function (): void {
    it('can create a return authorization with required fields', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect($rma)->toBeInstanceOf(ReturnAuthorization::class);
        expect($rma->id)->toBeString();
        expect($rma->rma_number)->toStartWith('RMA-');
        expect($rma->owner_type)->toBe('TestOwner');
        expect($rma->owner_id)->toBe('11111111-1111-4111-8111-000000000001');
        expect($rma->type)->toBe('refund');
        expect($rma->reason)->toBe('defective');
        expect($rma->status)->toBeInstanceOf(RmaDraft::class);
    });

    it('generates unique RMA numbers', function (): void {
        $rma1 = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $rma2 = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'exchange',
            'reason' => 'wrong_item',
        ]);

        expect($rma1->rma_number)->not->toBe($rma2->rma_number);
        expect($rma1->rma_number)->toStartWith('RMA-');
        expect($rma2->rma_number)->toStartWith('RMA-');
    });

    it('can create return authorization with all fields', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'rma_number' => 'RMA-CUSTOM-001',
            'original_shipment_id' => '01920000-0000-7000-8000-000000000701',
            'order_reference' => 'ORDER-456',
            'customer_id' => '01920000-0000-7000-8000-000000000702',
            'status' => 'approved',
            'type' => 'refund',
            'reason' => 'defective',
            'reason_details' => 'Item arrived damaged',
            'approved_by' => '01920000-0000-7000-8000-000000000722',
            'approved_at' => now(),
            'received_at' => now()->addDay(),
            'completed_at' => now()->addDays(2),
            'expires_at' => now()->addDays(30),
            'metadata' => ['priority' => 'high'],
        ]);

        expect($rma->rma_number)->toBe('RMA-CUSTOM-001');
        expect($rma->original_shipment_id)->toBe('01920000-0000-7000-8000-000000000701');
        expect($rma->order_reference)->toBe('ORDER-456');
        expect($rma->customer_id)->toBe('01920000-0000-7000-8000-000000000702');
        expect($rma->status)->toBeInstanceOf(RmaApproved::class);
        expect($rma->type)->toBe('refund');
        expect($rma->reason)->toBe('defective');
        expect($rma->reason_details)->toBe('Item arrived damaged');
        expect($rma->approved_by)->toBe('01920000-0000-7000-8000-000000000722');
        expect($rma->approved_at)->not->toBeNull();
        expect($rma->received_at)->not->toBeNull();
        expect($rma->completed_at)->not->toBeNull();
        expect($rma->expires_at)->not->toBeNull();
        expect($rma->metadata)->toBe(['priority' => 'high']);
    });

    it('has correct relationships', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'reference' => 'SHIP-001',
            'carrier_code' => 'fedex',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'original_shipment_id' => $shipment->id,
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect(app(ReadReturnShipment::class)->find((string) $rma->original_shipment_id)->id)->toBe($shipment->id);
        expect($rma->items())->toBeInstanceOf(HasMany::class);
    });

    it('has status helper methods', function (): void {
        $pending = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $approved = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'approved',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $completed = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'completed',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect($pending->isPending())->toBeTrue();
        expect($pending->isApproved())->toBeFalse();
        expect($pending->isCompleted())->toBeFalse();

        expect($approved->isPending())->toBeFalse();
        expect($approved->isApproved())->toBeTrue();
        expect($approved->isCompleted())->toBeFalse();

        expect($completed->isPending())->toBeFalse();
        expect($completed->isApproved())->toBeFalse();
        expect($completed->isCompleted())->toBeTrue();
    });

    it('checks if return authorization is expired', function (): void {
        $expired = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
            'expires_at' => now()->subDay(),
        ]);

        $notExpired = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
            'expires_at' => now()->addDay(),
        ]);

        $noExpiry = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'approved',
            'type' => 'refund',
            'reason' => 'defective',
            'expires_at' => now()->subDay(),
        ]);

        expect($expired->isExpired())->toBeTrue();
        expect($notExpired->isExpired())->toBeFalse();
        expect($noExpiry->isExpired())->toBeFalse();
    });

    it('returns reason enum', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $invalidRma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'invalid_reason',
        ]);

        expect($rma->getReasonEnum())->toBe(ReturnReason::Defective);
        expect($invalidRma->getReasonEnum())->toBeNull();
    });

    it('has pending and approved scopes', function (): void {
        ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => RmaPending::class,
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => RmaApproved::class,
            'type' => 'refund',
            'reason' => 'exchange',
        ]);

        ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'damaged',
        ]);

        $pendingResults = ReturnAuthorization::pending()->get();
        $approvedResults = ReturnAuthorization::approved()->get();

        expect($pendingResults)->toHaveCount(1);
        expect($pendingResults->first()->status)->toBeInstanceOf(RmaPending::class);

        expect($approvedResults)->toHaveCount(1);
        expect($approvedResults->first()->status)->toBeInstanceOf(RmaApproved::class);
    });

    it('cascades delete to items', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        ReturnAuthorizationItem::create([
            'return_authorization_id' => $rma->id,
            'name' => 'Item 1',
            'quantity_requested' => 1,
            'reason' => 'defective',
        ]);

        ReturnAuthorizationItem::create([
            'return_authorization_id' => $rma->id,
            'name' => 'Item 2',
            'quantity_requested' => 2,
            'reason' => 'wrong_size',
        ]);

        expect(ReturnAuthorizationItem::count())->toBe(2);

        $rma->delete();

        expect(ReturnAuthorizationItem::count())->toBe(0);
    });

    it('resolves the linked return shipment through its feature API', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $returnShipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'reference' => 'RETURN-001',
            'carrier_code' => 'fedex',
            'shippable_type' => ReturnAuthorization::class,
            'shippable_id' => $rma->id,
            'origin_address' => ['name' => 'Customer'],
            'destination_address' => ['name' => 'Warehouse'],
        ]);

        $rma->refresh();

        expect(app(ReadReturnShipment::class)->linkedShipmentId($rma->getMorphClass(), $rma->id))->toBe($returnShipment->id);
    });

    it('does not delete an authorization while its return shipment exists', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $returnShipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'reference' => 'RETURN-DELETE-GUARD',
            'carrier_code' => 'fedex',
            'shippable_type' => ReturnAuthorization::class,
            'shippable_id' => $rma->id,
            'origin_address' => ['name' => 'Customer'],
            'destination_address' => ['name' => 'Warehouse'],
        ]);

        expect(fn (): ?bool => $rma->delete())
            ->toThrow(DomainException::class);
        expect(Shipment::query()->whereKey($returnShipment->getKey())->exists())->toBeTrue();
        expect(ReturnAuthorization::query()->whereKey($rma->getKey())->exists())->toBeTrue();
    });

    it('returns null when no return shipment exists', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect(app(ReadReturnShipment::class)->linkedShipmentId($rma->getMorphClass(), $rma->id))->toBeNull();
    });

    it('has isRejected status helper', function (): void {
        $rejected = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'rejected',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $pending = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect($rejected->isRejected())->toBeTrue();
        expect($pending->isRejected())->toBeFalse();
    });

    it('has isReceived status helper', function (): void {
        $received = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'received',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $pending = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect($received->isReceived())->toBeTrue();
        expect($pending->isReceived())->toBeFalse();
    });

    it('has isCancelled status helper', function (): void {
        $cancelled = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'cancelled',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        $pending = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
        ]);

        expect($cancelled->isCancelled())->toBeTrue();
        expect($pending->isCancelled())->toBeFalse();
    });

    it('returns false for isExpired when expires_at is null', function (): void {
        $rma = ReturnAuthorization::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '11111111-1111-4111-8111-000000000001',
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'defective',
            'expires_at' => null,
        ]);

        expect($rma->isExpired())->toBeFalse();
    });
});
