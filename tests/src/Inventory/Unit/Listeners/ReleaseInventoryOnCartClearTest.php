<?php

declare(strict_types=1);

use AIArmada\Cart\Events\CartDestroyed;
use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\ReleaseInventoryOnCartClear;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartReservationIdentity;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;

beforeEach(function (): void {
    $this->item = InventoryItem::create(['name' => 'Test Product']);
    $this->location = InventoryLocation::factory()->create();
    $this->level = InventoryLevel::factory()->create([
        'inventoryable_type' => $this->item->getMorphClass(),
        'inventoryable_id' => $this->item->getKey(),
        'location_id' => $this->location->id,
        'quantity_on_hand' => 100,
        'quantity_reserved' => 0,
    ]);
    $this->allocationService = app(InventoryAllocationService::class);
    $this->listener = new ReleaseInventoryOnCartClear($this->allocationService);
});

describe('ReleaseInventoryOnCartClear', function (): void {
    describe('handleCleared', function (): void {
        it('releases allocations when cartId property exists', function (): void {
            $this->allocationService->allocate($this->item, 10, 'clear-cart-123', 30);

            expect(InventoryAllocation::where('cart_id', 'clear-cart-123')->count())->toBe(1);

            $event = new class
            {
                public string $cartId = 'clear-cart-123';
            };

            $this->listener->handleCleared($event);

            expect(InventoryAllocation::where('cart_id', 'clear-cart-123')->count())->toBe(0);
        });

        it('releases allocations when cart_id property exists', function (): void {
            $this->allocationService->allocate($this->item, 10, 'clear-cart-456', 30);

            $event = new class
            {
                public string $cart_id = 'clear-cart-456';
            };

            $this->listener->handleCleared($event);

            expect(InventoryAllocation::where('cart_id', 'clear-cart-456')->count())->toBe(0);
        });

        it('extracts cart id from cart object with getId method', function (): void {
            $this->allocationService->allocate($this->item, 5, 'clear-cart-789', 30);

            $cart = new class
            {
                public function getId(): string
                {
                    return 'clear-cart-789';
                }
            };

            $event = new class($cart)
            {
                public function __construct(public object $cart) {}
            };

            $this->listener->handleCleared($event);

            expect(InventoryAllocation::where('cart_id', 'clear-cart-789')->count())->toBe(0);
        });

        it('handles event with no cart identifier gracefully', function (): void {
            $event = new class {};

            expect(fn () => $this->listener->handleCleared($event))->not->toThrow(Exception::class);
        });

        it('extracts cart id from cart with getIdentifier and instance methods', function (): void {
            $reference = CartReservationIdentity::referenceFor('user', 'default');
            $this->allocationService->allocate($this->item, 5, $reference, 30);

            $cart = new class
            {
                public function getId(): ?string
                {
                    return null;
                }

                public function getIdentifier(): string
                {
                    return 'user';
                }

                public function instance(): string
                {
                    return 'default';
                }
            };

            $event = new class($cart)
            {
                public function __construct(public object $cart) {}
            };

            $this->listener->handleCleared($event);

            expect(InventoryAllocation::where('cart_id', $reference)->count())->toBe(0);
        });

        it('does not release reservations belonging to another cart with an ambiguous identifier pair', function (): void {
            $referenceA = CartReservationIdentity::referenceFor('shop_a', 'default');
            $referenceB = CartReservationIdentity::referenceFor('shop', 'a_default');

            expect($referenceA)->not->toBe($referenceB);

            $this->allocationService->allocate($this->item, 4, 'cart-a-id', 30, cartReference: $referenceA);
            $this->allocationService->allocate($this->item, 3, 'cart-b-id', 30, cartReference: $referenceB);

            $this->listener->handleCleared(
                new CartDestroyed(identifier: 'shop_a', instance: 'default', cartId: 'cart-a-id')
            );

            expect(InventoryAllocation::where('cart_id', 'cart-a-id')->count())->toBe(0)
                ->and(InventoryAllocation::where('cart_id', 'cart-b-id')->count())->toBe(1)
                ->and(InventoryAllocation::where('cart_id', 'cart-b-id')->value('quantity'))->toBe(3);
        });
    });

    describe('handleDestroyed', function (): void {
        it('releases allocations when cart is destroyed', function (): void {
            $this->allocationService->allocate($this->item, 10, 'destroy-cart-123', 30);

            $event = new class
            {
                public string $cartId = 'destroy-cart-123';
            };

            $this->listener->handleDestroyed($event);

            expect(InventoryAllocation::where('cart_id', 'destroy-cart-123')->count())->toBe(0);
        });
    });
});
